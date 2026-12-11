#!/usr/bin/env python3
"""Point d'entrée du worker d'analyse EZScore (protocole ``ezscore.analysis-job.v2``).

Rôle : valider un job d'analyse (enveloppe JSON) puis le dispatcher vers
``analysis.jobs.dispatch_job``. Aucune analyse n'est importée avant la
validation du contrat, afin qu'un job invalide ne déclenche aucun import.

Pipeline :
    1. prepare  : lecture de l'enveloppe JSON du job ;
    2. validate : protocole, job_id, cible, racine attendue, chemins et CUDA ;
    3. dispatch : import différé de ``jobs.dispatch_job`` puis exécution ;
    4. report   : événement JSON ``job_complete`` / ``job_exit`` / ``job_error``.

Entrées : ``--job-file`` (chemin de l'enveloppe JSON du job).
Sorties : événements JSON sur stdout/stderr ; code de retour 0, rc du job, ou 70.
Modèles : aucun directement ; délègue aux moteurs d'analyse du paquet ``jobs``.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path
from typing import Any

PROTOCOL = "ezscore.analysis-job.v2"
ALLOWED_TARGETS = {"dev", "prod"}


def _norm(path: Path) -> str:
    """Normalise un chemin absolu pour comparaison insensible à la casse (Windows).

    Args:
        path: chemin à normaliser.

    Returns:
        str: chemin absolu en minuscules de casse normalisée (``normcase``).
    """
    return os.path.normcase(os.path.abspath(str(path)))


def _is_under(path: Path, root: Path) -> bool:
    """Vérifie qu'un chemin réside strictement sous une racine autorisée.

    Args:
        path: chemin candidat.
        root: racine autorisée.

    Returns:
        bool: True si ``path`` est égal à ``root`` ou contenu dedans.
    """
    try:
        Path(_norm(path)).relative_to(Path(_norm(root)))
        return True
    except ValueError:
        return False


def _validate_paths(value: Any, root: Path) -> None:
    """Valide récursivement les chemins absolus portés par le job.

    Seuls les chemins absolus de type lecteur (``X:\\`` ou ``X:/``) sont
    contrôlés : tout chemin hors de ``root`` lève une erreur.

    Args:
        value: fragment d'enveloppe JSON (dict, list, str ou autre).
        root: racine autorisée pour les chemins du job.

    Raises:
        RuntimeError: si un chemin absolu pointe hors de ``root``.
    """
    if isinstance(value, dict):
        for nested in value.values():
            _validate_paths(nested, root)
        return
    if isinstance(value, (list, tuple)):
        for nested in value:
            _validate_paths(nested, root)
        return
    if not isinstance(value, str):
        return

    # Validate only absolute drive paths carried by the job.
    if len(value) >= 3 and value[1:3] in {":\\", ":/"}:
        candidate = Path(value)
        if not _is_under(candidate, root):
            raise RuntimeError(f"job_path_outside_target_root:{value}")


def _require_cuda_if_needed(job: dict) -> None:
    """Exige un runtime CUDA disponible lorsque le job déclare ``resource_class=gpu``.

    Args:
        job: enveloppe du job validée partiellement.

    Raises:
        RuntimeError: si torch est indisponible ou si aucun GPU CUDA n'est visible.
    """
    if str(job.get("resource_class") or "gpu").lower() != "gpu":
        return
    try:
        import torch
    except Exception as exc:
        raise RuntimeError(f"cuda_runtime_unavailable:{exc}") from exc
    if not bool(torch.cuda.is_available()):
        raise RuntimeError("cuda_required_but_unavailable")


def validate_job(job: dict, root: Path) -> None:
    """Valide le contrat complet d'un job d'analyse avant tout dispatch.

    Contrôles : protocole, ``job_id`` positif, cible (dev/prod) cohérente avec
    l'environnement, racine attendue (``EZS_EXPECTED_ROOT``), présence du
    ``kind``, chemins confinés à ``root``, et CUDA si requis.

    Args:
        job: enveloppe JSON du job (doit être un dict).
        root: racine du dépôt attendue (parents[1] de ce fichier).

    Raises:
        RuntimeError: code d'erreur explicite (``unsupported_job_protocol``,
            ``invalid_job_id``, ``job_path_outside_target_root``, etc.).
    """
    if job.get("protocol") != PROTOCOL:
        raise RuntimeError(
            f"unsupported_job_protocol:{job.get('protocol')!r};expected={PROTOCOL}"
        )

    try:
        job_id = int(job["job_id"])
    except Exception as exc:
        raise RuntimeError("invalid_job_id") from exc
    if job_id <= 0:
        raise RuntimeError("invalid_job_id")

    target = str(job.get("target") or "").lower()
    if target not in ALLOWED_TARGETS:
        raise RuntimeError(f"invalid_job_target:{target!r}")

    env_target = str(os.environ.get("EZS_TARGET") or "").lower()
    if env_target and env_target != target:
        raise RuntimeError(
            f"job_target_mismatch:envelope={target};environment={env_target}"
        )

    expected_root = os.environ.get("EZS_EXPECTED_ROOT")
    if expected_root and _norm(Path(expected_root)) != _norm(root):
        raise RuntimeError(
            f"job_root_mismatch:actual={root};expected={expected_root}"
        )

    if not str(job.get("kind") or "").strip():
        raise RuntimeError("job_kind_missing")

    _validate_paths(job.get("paths") or {}, root)
    _require_cuda_if_needed(job)


def main() -> int:
    """Point d'entrée CLI : lit le job, le valide, dispatche, rapporte en JSON.

    Returns:
        int: 0 si le job réussit, le code de retour du job sinon, 70 en cas
        d'erreur de validation ou d'exécution (événement ``job_error`` sur stderr).
    """
    parser = argparse.ArgumentParser(prog="EZScore analysis worker entrypoint")
    parser.add_argument("--job-file", required=True)
    args = parser.parse_args()

    root = Path(__file__).resolve().parents[1]
    job_path = Path(args.job_file)

    try:
        # Phase prepare : lecture de l'enveloppe JSON du job.
        job = json.loads(job_path.read_text(encoding="utf-8"))
        if not isinstance(job, dict):
            raise RuntimeError("job_envelope_must_be_object")

        # Phase validate : contrat complet avant tout import d'analyse.
        validate_job(job, root)

        # Phase dispatch : import différé — un job invalide ne déclenche aucun
        # import des moteurs d'analyse.
        # Import after contract validation so invalid jobs cannot trigger analysis imports.
        analysis_dir = Path(__file__).resolve().parent
        if str(analysis_dir) not in sys.path:
            sys.path.insert(0, str(analysis_dir))
        from jobs import dispatch_job

        rc = dispatch_job(job, root)
        # Phase report : événement JSON job_exit si le job a échoué.
        if rc != 0:
            print(json.dumps({
                "event": "job_exit",
                "job_id": int(job["job_id"]),
                "returncode": int(rc),
            }, ensure_ascii=False), flush=True)
            return int(rc)

        # Phase report : événement JSON job_complete en cas de succès.
        print(json.dumps({
            "event": "job_complete",
            "job_id": int(job["job_id"]),
            "kind": str(job["kind"]),
            "protocol": PROTOCOL,
        }, ensure_ascii=False), flush=True)
        return 0

    except Exception as exc:
        # Phase report : événement JSON job_error sur stderr, code de retour 70.
        print(json.dumps({
            "event": "job_error",
            "error": str(exc),
            "protocol": PROTOCOL,
        }, ensure_ascii=False), file=sys.stderr, flush=True)
        return 70


if __name__ == "__main__":
    raise SystemExit(main())
