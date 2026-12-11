#!/usr/bin/env python3
"""Worker desktop d'analyse audio EZScore (STEMS, CHORDS, LYRICS).

Application tkinter autonome qui se connecte à l'API interne d'EZScore,
réclame des jobs d'analyse (séparation de stems, accords, paroles), les
exécute via des scripts Python dédiés du dossier ``analysis/`` et publie
la progression en temps réel.

Points d'entrée :
    - WorkerWindow : fenêtre principale, lancée par
      ``python worker_app/ezscore_analysis_worker.pyw``.
    - WorkerEngine : moteur de la boucle heartbeat / claim / exécution.
    - run_headless.py : variante sans fenêtre qui instancie WorkerEngine
      avec un stub tkinter.
"""

from __future__ import annotations

import json
import os
import queue
import socket
import subprocess
import sys
import threading
import time
import traceback
import urllib.error
import urllib.request
import uuid
import webbrowser
from datetime import datetime
from pathlib import Path
import tkinter as tk
from tkinter import filedialog, messagebox, ttk


APP_VERSION = "R33.2"
HEARTBEAT_SECONDS = 2.0
CLAIM_SECONDS = 1.5

WINDOWS_NO_WINDOW = getattr(subprocess, "CREATE_NO_WINDOW", 0)


def now_text() -> str:
    """Retourne l'heure courante au format ``HH:MM:SS``."""
    return datetime.now().strftime("%H:%M:%S")


def project_root() -> Path:
    """Retourne la racine du projet (dossier parent de ``worker_app``).

    Returns:
        Chemin absolu de la racine du dépôt EZScore.
    """
    return Path(__file__).resolve().parents[1]


def read_env_local(root: Path) -> dict[str, str]:
    """Lit le fichier ``.env.local`` à la racine du projet.

    Args:
        root: Racine du projet contenant éventuellement ``.env.local``.

    Returns:
        Dictionnaire des variables définies, valeurs déquotées. Dictionnaire
        vide si le fichier est absent.
    """
    result: dict[str, str] = {}
    path = root / ".env.local"
    if not path.is_file():
        return result

    for raw in path.read_text(encoding="utf-8", errors="replace").splitlines():
        line = raw.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        result[key.strip()] = value
    return result


def browser_url(root: Path) -> str:
    """Retourne l'URL publique EZScore ouverte dans le navigateur.

    Priorité : variable d'environnement ``EZSCORE_BROWSER_URL``, puis
    ``.env.local``, puis l'URL de production par défaut.

    Args:
        root: Racine du projet (pour lire ``.env.local``).

    Returns:
        URL de base sans slash final.
    """
    env = read_env_local(root)
    return (
        os.environ.get("EZSCORE_BROWSER_URL")
        or env.get("EZSCORE_BROWSER_URL")
        or "https://ezscore.logandplay.com"
    ).rstrip("/")


def local_server_url() -> str:
    """Retourne l'URL du serveur EZScore autonome local (FrankenPHP, :8501)."""
    return "http://127.0.0.1:8501"


def local_server_pid(root: Path) -> int | None:
    """Lit le PID du serveur web local depuis ``var/runtime/ezscore-web.pid``.

    Args:
        root: Racine du projet.

    Returns:
        PID strictement positif, ou ``None`` si le fichier est absent ou
        invalide.
    """
    path = root / "var" / "runtime" / "ezscore-web.pid"
    try:
        value = int(path.read_text(encoding="ascii", errors="ignore").strip())
        return value if value > 0 else None
    except Exception:
        return None


def local_server_alive(timeout: float = 0.8) -> tuple[bool, int | None]:
    """Vérifie que le serveur local répond sur ``/fr/login``.

    Args:
        timeout: Délai maximum de la requête HTTP en secondes.

    Returns:
        Tuple ``(vivant, pid)``. Un code HTTP 4xx prouve que le serveur est
        vivant même si la page de login n'est pas un succès 2xx.
    """
    root = project_root()
    pid = local_server_pid(root)

    req = urllib.request.Request(
        local_server_url() + "/fr/login",
        headers={"User-Agent": f"EZScore-Analysis-Worker/{APP_VERSION}"},
        method="GET",
    )
    try:
        with urllib.request.urlopen(req, timeout=timeout) as response:
            return 200 <= int(response.status) < 500, pid
    except urllib.error.HTTPError as exc:
        # HTTP 4xx proves that the local HTTP server is alive.
        return 400 <= int(exc.code) < 500, pid
    except Exception:
        return False, pid


class ApiClient:
    """Client HTTP de l'API interne « desktop » d'EZScore.

    Attributs:
        base_url: URL de base de l'API (sans slash final).
        token: Jeton ``ANALYSIS_WORKER_TOKEN`` envoyé dans l'en-tête
            ``X-EZScore-Analysis-Token``.
    """

    def __init__(self, base_url: str, token: str):
        """Initialise le client.

        Args:
            base_url: URL de base de l'API EZScore.
            token: Jeton d'authentification du worker.
        """
        self.base_url = base_url.rstrip("/")
        self.token = token

    def request(self, method: str, path: str, payload: dict | None = None, timeout: float = 20.0):
        """Exécute une requête HTTP JSON contre l'API interne.

        Args:
            method: Verbe HTTP (``GET``, ``POST``…).
            path: Chemin relatif de l'endpoint (ex. ``/internal/...``).
            payload: Corps JSON envoyé, ou ``None`` pour une requête sans corps.
            timeout: Délai maximum en secondes.

        Returns:
            Corps de réponse décodé en JSON (``None`` pour un 204,
            ``{}`` pour un corps vide).

        Raises:
            RuntimeError: Sur erreur HTTP (4xx/5xx), avec le corps tronqué.
        """
        data = None
        headers = {
            "Accept": "application/json",
            "X-EZScore-Analysis-Token": self.token,
            "User-Agent": f"EZScore-Analysis-Worker/{APP_VERSION}",
        }
        if payload is not None:
            data = json.dumps(payload).encode("utf-8")
            headers["Content-Type"] = "application/json"

        req = urllib.request.Request(
            self.base_url + path,
            data=data,
            headers=headers,
            method=method,
        )
        try:
            with urllib.request.urlopen(req, timeout=timeout) as response:
                body = response.read()
                if response.status == 204:
                    return None
                if not body:
                    return {}
                return json.loads(body.decode("utf-8"))
        except urllib.error.HTTPError as exc:
            body = exc.read().decode("utf-8", errors="replace")
            raise RuntimeError(f"HTTP {exc.code} {path}: {body[:500]}") from exc

    def post(self, path: str, payload: dict | None = None, timeout: float = 20.0):
        """Envoie une requête POST JSON.

        Args:
            path: Chemin relatif de l'endpoint.
            payload: Corps JSON (dictionnaire vide par défaut).
            timeout: Délai maximum en secondes.

        Returns:
            Réponse décodée (voir :meth:`request`).
        """
        return self.request("POST", path, payload or {}, timeout)

    def get(self, path: str, timeout: float = 20.0):
        """Envoie une requête GET.

        Args:
            path: Chemin relatif de l'endpoint.
            timeout: Délai maximum en secondes.

        Returns:
            Réponse décodée (voir :meth:`request`).
        """
        return self.request("GET", path, None, timeout)


class WorkerEngine:
    """Moteur du worker : boucle heartbeat / claim / exécution des jobs.

    Attributs:
        app: Application hôte (fenêtre ou stub headless) qui fournit la file
            d'événements ``events``.
        root: Racine du projet.
        worker_id: Identifiant unique ``hostname-uuid`` envoyé à l'API.
        api: Client API (``None`` tant que :meth:`configure` n'a pas tourné).
        running / paused: Drapeaux d'état de la boucle.
        stop_event: Événement de demande d'arrêt.
        current_process: Sous-processus Python en cours d'exécution.
        current_job: Métadonnées du job en cours (ou ``None``).
        engine_python: Exécutable Python compatible STEM (torch/CUDA).
        capabilities: Capacités publiées dans les heartbeats.
    """

    def __init__(self, app: "WorkerWindow"):
        """Initialise le moteur.

        Args:
            app: Application hôte (WorkerWindow ou stub headless) exposant
                une file ``events``.
        """
        self.app = app
        self.root = project_root()
        self.worker_id = f"{socket.gethostname()}-{uuid.uuid4().hex[:8]}"
        self.api: ApiClient | None = None
        self.running = False
        self.paused = False
        self.stop_event = threading.Event()
        self.current_process: subprocess.Popen | None = None
        self.current_job: dict | None = None
        self.engine_python: str | None = None
        self.capabilities: dict = {}

    def log(self, message: str) -> None:
        """Journalise un message horodaté dans la console et le fichier de log.

        Args:
            message: Ligne à journaliser (sans horodatage).
        """
        line = f"[{now_text()}] {message}"
        self.app.events.put(("log", line))
        log_dir = self.root / "var" / "log"
        log_dir.mkdir(parents=True, exist_ok=True)
        with (log_dir / "analysis-worker-desktop.log").open("a", encoding="utf-8", errors="replace") as fh:
            fh.write(line + "\n")

    def discover_python(self) -> tuple[str | None, dict]:
        """Sonde les candidats Python pour trouver un interpréteur STEM valide.

        Un candidat est valide s'il importe ``torch``, ``bs_roformer`` et
        ``mel_band_roformer`` et expose CUDA.

        Returns:
            Tuple ``(exécutable, capacités)``. ``exécutable`` vaut ``None``
            si aucun candidat ne convient ; ``capacités`` contient alors la
            clé ``errors`` avec les derniers échecs.
        """
        env = read_env_local(self.root)
        candidates: list[str] = []
        for candidate in [
            os.environ.get("EZSCORE_STEM_PYTHON"),
            env.get("EZSCORE_STEM_PYTHON"),
            str(self.root / ".venv-py313" / "Scripts" / "python.exe"),
            sys.executable,
            "python",
        ]:
            if candidate and candidate not in candidates:
                candidates.append(candidate)

        probe = (
            "import json,torch,bs_roformer,mel_band_roformer;"
            "print(json.dumps({"
            "'python':__import__('sys').executable,"
            "'torch':torch.__version__,"
            "'cuda':bool(torch.cuda.is_available()),"
            "'gpu':torch.cuda.get_device_name(0) if torch.cuda.is_available() else None"
            "}))"
        )

        failures = []
        for candidate in candidates:
            try:
                proc = subprocess.run(
                    [candidate, "-c", probe],
                    stdout=subprocess.PIPE,
                    stderr=subprocess.PIPE,
                    text=True,
                    encoding="utf-8",
                    errors="replace",
                    timeout=20,
                    check=False,
                    creationflags=WINDOWS_NO_WINDOW if os.name == "nt" else 0,
                )
                if proc.returncode != 0:
                    failures.append(f"{candidate}: {proc.stderr.strip()[-250:]}")
                    continue
                data = json.loads(proc.stdout.strip().splitlines()[-1])
                data["bs_roformer"] = True
                data["mel_band_roformer"] = True
                return str(data["python"]), data
            except Exception as exc:
                failures.append(f"{candidate}: {exc}")

        return None, {"errors": failures[-5:]}

    def configure(self) -> None:
        """Configure le client API et valide les prérequis runtime.

        Lit ``EZSCORE_WORKER_URL`` et ``ANALYSIS_WORKER_TOKEN``, découvre le
        Python STEM, vérifie CUDA et ffmpeg, puis publie la configuration.

        Raises:
            RuntimeError: Si le token est absent, si aucun Python STEM
                compatible n'est trouvé, si CUDA est indisponible ou si
                ffmpeg est introuvable dans le PATH.
        """
        env = read_env_local(self.root)
        base_url = (
            os.environ.get("EZSCORE_WORKER_URL")
            or env.get("EZSCORE_WORKER_URL")
            or "http://127.0.0.1:8501"
        )
        token = os.environ.get("ANALYSIS_WORKER_TOKEN") or env.get("ANALYSIS_WORKER_TOKEN") or ""
        if not token:
            raise RuntimeError("ANALYSIS_WORKER_TOKEN absent de .env.local.")

        self.api = ApiClient(base_url, token)
        self.engine_python, self.capabilities = self.discover_python()
        self.capabilities["ffmpeg"] = bool(self._which("ffmpeg"))
        self.capabilities["project"] = str(self.root)
        self.capabilities["protocol"] = "ezscore.worker.desktop.v1"

        self.app.events.put(("connection_config", {
            "url": base_url,
            "python": self.engine_python or "INTRouvable",
            "capabilities": self.capabilities,
        }))

        if not self.engine_python:
            raise RuntimeError(
                "Aucun Python compatible trouvé. Il faut bs_roformer + mel_band_roformer."
            )
        if not self.capabilities.get("cuda"):
            raise RuntimeError("CUDA n'est pas disponible dans le Python STEM sélectionné.")
        if not self.capabilities.get("ffmpeg"):
            raise RuntimeError("FFmpeg introuvable dans PATH.")

    def _which(self, name: str) -> str | None:
        """Retourne le chemin de l'exécutable ``name`` trouvé dans le PATH."""
        import shutil
        return shutil.which(name)

    def start(self) -> None:
        """Démarre la boucle du worker dans un thread arrière-plan (idempotent)."""
        if self.running:
            return
        self.stop_event.clear()
        self.running = True
        threading.Thread(target=self._loop, name="worker-loop", daemon=True).start()

    def request_stop(self) -> None:
        """Demande l'arrêt de la boucle du worker."""
        self.stop_event.set()
        self.running = False

    def pause(self, value: bool = True) -> None:
        """Met en pause ou reprend la réclamation de jobs.

        Args:
            value: ``True`` pour passer en pause, ``False`` pour reprendre.
        """
        self.paused = value
        self.app.events.put(("status", "PAUSE" if value else "RUNNING"))

    def cancel_current(self) -> None:
        """Termine le sous-processus Python du job en cours, s'il y en a un."""
        proc = self.current_process
        if proc and proc.poll() is None:
            self.log("Annulation demandée pour le processus Python courant.")
            try:
                proc.terminate()
            except Exception:
                pass

    def _heartbeat_payload(self, status: str) -> dict:
        """Construit le corps JSON d'un heartbeat.

        Args:
            status: État déclaré (``idle``, ``busy``, ``paused``, ``starting``).

        Returns:
            Dictionnaire sérialisable avec worker_id, version, capacités et
            job courant.
        """
        return {
            "worker_id": self.worker_id,
            "version": APP_VERSION,
            "status": status,
            "capabilities": self.capabilities,
            "current_job": self.current_job,
        }

    def _send_heartbeat(self, status: str) -> None:
        """Envoie un heartbeat à l'API et applique les commandes reçues.

        Args:
            status: État déclaré dans le heartbeat.
        """
        assert self.api is not None
        response = self.api.post("/internal/analysis/desktop/heartbeat", self._heartbeat_payload(status))
        self.app.events.put(("txrx", "RX/TX OK"))
        for command in (response or {}).get("commands", []):
            self._handle_command(command)

    def _handle_command(self, item: dict) -> None:
        """Applique une commande reçue du serveur puis la confirme (ACK).

        Commandes supportées : ``pause``, ``resume``, ``cancel_current``,
        ``shutdown``, ``reload``.

        Args:
            item: Dictionnaire ``{"command": ..., "id": ...}``.
        """
        command = str(item.get("command", "")).strip()
        command_id = str(item.get("id", "")).strip()
        self.log(f"Commande EZScore reçue: {command}")

        if command == "pause":
            self.pause(True)
        elif command == "resume":
            self.pause(False)
        elif command == "cancel_current":
            self.cancel_current()
        elif command == "shutdown":
            self.request_stop()
        elif command == "reload":
            self.log("Commande reload reçue; les capacités seront revalidées au prochain démarrage.")

        if command_id and self.api:
            try:
                self.api.post(f"/internal/analysis/desktop/commands/{command_id}/ack", {})
            except Exception as exc:
                self.log(f"ACK commande impossible: {exc}")

    def _loop(self) -> None:
        """Boucle principale : configure, dit hello, puis heartbeat / claim."""
        try:
            self.configure()
            assert self.api is not None

            hello = self.api.post("/internal/analysis/desktop/hello", self._heartbeat_payload("starting"))
            self.app.events.put(("status", "CONNECTÉ"))
            self.log(f"Connexion EZScore établie. worker_id={self.worker_id}")
            for command in (hello or {}).get("commands", []):
                self._handle_command(command)

            last_heartbeat = 0.0
            last_claim = 0.0

            while not self.stop_event.is_set():
                now = time.monotonic()
                if now - last_heartbeat >= HEARTBEAT_SECONDS:
                    self._send_heartbeat("paused" if self.paused else ("busy" if self.current_job else "idle"))
                    last_heartbeat = now

                if not self.paused and self.current_job is None and now - last_claim >= CLAIM_SECONDS:
                    job = self.api.post("/internal/analysis/desktop/jobs/claim", {})
                    last_claim = now
                    if job:
                        self._run_job(job)

                time.sleep(0.15)

        except Exception as exc:
            self.log(f"ERREUR WORKER: {exc}")
            self.log(traceback.format_exc())
            self.app.events.put(("status", "ERREUR"))
            self.app.events.put(("error", str(exc)))
        finally:
            self.current_job = None
            self.current_process = None
            self.running = False

    def _run_job(self, job: dict) -> None:
        """Exécute un job réclamé (stems, chords ou lyrics).

        Args:
            job: Dictionnaire job fourni par l'endpoint ``jobs/claim``.
        """
        assert self.api is not None
        assert self.engine_python is not None

        if job.get("kind") == "chords":
            self._run_chord_job(job)
            return

        if job.get("kind") == "lyrics":
            from lyrics_worker_r37 import run_lyrics_job
            run_lyrics_job(self, job)
            return

        if job.get("kind") != "stems":
            self.log(f"Job #{job.get('job_id')} ignoré: kind={job.get('kind')}")
            self.api.post(f"/internal/analysis/desktop/jobs/{job['job_id']}/fail", {"error": "unsupported_job_kind"})
            return

        job_id = int(job["job_id"])
        song = job.get("song") or {}
        paths = job.get("paths") or {}
        request = job.get("request") or {}

        self.current_job = {
            "job_id": job_id,
            "song_id": job.get("song_id"),
            "kind": "stems",
            "title": song.get("title"),
            "artist": song.get("artist"),
            "progress": 1,
        }
        self.app.events.put(("job", self.current_job.copy()))
        self.log(f"Job #{job_id} pris: {song.get('artist')} — {song.get('title')}")

        command = [
            self.engine_python,
            str(self.root / "analysis" / "stems_only.py"),
            "--source", str(paths["source"]),
            "--audio-hash", str(request.get("audio_sha256") or ""),
            "--storage-root", str(paths["storage_root"]),
            "--progress-file", str(paths["progress_file"]),
        ]
        if bool(request.get("force")):
            command.append("--force")

        env = os.environ.copy()
        env.setdefault("BS_ROFORMER_MODELS_PATH", r"H:\EZScoreModels\bs-roformer")
        env.setdefault("MELBAND_ROFORMER_MODELS_PATH", r"H:\EZScoreModels\melband-roformer")
        env.setdefault("EZSCORE_RUNTIME_TMP", r"H:\Temp\EZScore")
        env.setdefault("EZSCORE_STEM_DEVICE", "cuda:0")
        env["PYTHONUTF8"] = "1"
        env["PYTHONIOENCODING"] = "utf-8"

        self.log("Python: " + self.engine_python)
        self.log("Commande STEMS lancée.")

        proc = subprocess.Popen(
            command,
            cwd=str(self.root),
            env=env,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            encoding="utf-8",
            errors="replace",
            bufsize=1,
            creationflags=WINDOWS_NO_WINDOW if os.name == "nt" else 0,
        )
        self.current_process = proc

        process_output: queue.Queue[str | None] = queue.Queue()

        def _read_process_output() -> None:
            if proc.stdout is None:
                process_output.put(None)
                return
            try:
                for line in proc.stdout:
                    process_output.put(line.rstrip())
            finally:
                process_output.put(None)

        threading.Thread(target=_read_process_output, daemon=True).start()

        progress_path = Path(str(paths["progress_file"]))
        stem_log_path = Path(str(paths["log_file"]))

        try:
            progress_path.unlink(missing_ok=True)
        except Exception:
            pass

        last_progress = -1
        last_log_size = stem_log_path.stat().st_size if stem_log_path.is_file() else 0
        last_db_update = 0.0
        last_job_heartbeat = 0.0

        while proc.poll() is None:
            if self.stop_event.is_set():
                proc.terminate()
                break

            while True:
                try:
                    line = process_output.get_nowait()
                except queue.Empty:
                    break
                if line:
                    self.log(line)

            if stem_log_path.is_file():
                try:
                    with stem_log_path.open("r", encoding="utf-8", errors="replace") as fh:
                        fh.seek(last_log_size)
                        chunk = fh.read()
                        last_log_size = fh.tell()
                    if chunk:
                        for line in chunk.splitlines():
                            self.app.events.put(("engine_log", line))
                except Exception:
                    pass

            progress = self._read_progress(progress_path)
            if progress:
                pct = int(progress.get("percent", 0))
                self.current_job["progress"] = pct
                self.current_job["stage"] = progress.get("stage")
                self.current_job["message"] = progress.get("message")
                self.app.events.put(("progress", progress))

                now = time.monotonic()
                if pct != last_progress and now - last_db_update >= 0.8:
                    try:
                        self.api.post(
                            f"/internal/analysis/desktop/jobs/{job_id}/progress",
                            {"progress": pct},
                            timeout=10,
                        )
                    except Exception as exc:
                        self.log(f"Progression API non publiée: {exc}")
                    last_progress = pct
                    last_db_update = now

            now = time.monotonic()
            if now - last_job_heartbeat >= HEARTBEAT_SECONDS:
                try:
                    self._send_heartbeat("busy")
                except Exception as exc:
                    self.log(f"Heartbeat pendant job impossible: {exc}")
                last_job_heartbeat = now

            time.sleep(0.35)

        return_code = proc.wait()
        self.current_process = None

        # R27.2 PLAYBACK PROXY STAGE
        # Desktop Worker executes stems_only.py directly and bypasses
        # App\Service\SongStemWorker. Build Opus proxies here before complete.
        proxy_error = None

        if return_code == 0:
            proxy_script = self.root / "analysis" / "build_playback_proxies.py"

            if not proxy_script.is_file():
                return_code = 90
                proxy_error = "playback_proxy_builder_missing"
                self.log("ERREUR: build_playback_proxies.py introuvable.")
            else:
                proxy_command = [
                    self.engine_python,
                    str(proxy_script),
                    "--source", str(paths["source"]),
                    "--storage-root", str(paths["storage_root"]),
                    "--progress-file", str(paths["progress_file"]),
                ]

                self.log("Génération des proxies Opus 192 kb/s lancée.")

                proxy_proc = subprocess.Popen(
                    proxy_command,
                    cwd=str(self.root),
                    env=env,
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    encoding="utf-8",
                    errors="replace",
                    bufsize=1,
                    creationflags=WINDOWS_NO_WINDOW if os.name == "nt" else 0,
                )
                self.current_process = proxy_proc

                if proxy_proc.stdout is not None:
                    for line in proxy_proc.stdout:
                        line = line.rstrip()
                        if line:
                            self.log("[OPUS] " + line)

                proxy_return_code = proxy_proc.wait()
                self.current_process = None

                if proxy_return_code != 0:
                    return_code = proxy_return_code
                    proxy_error = f"playback_proxy_exit_{proxy_return_code}"
                    self.log(f"Échec génération Opus: {proxy_error}")
                else:
                    self.log("Proxies Opus générés.")

        if return_code == 0:
            try:
                self.api.post(f"/internal/analysis/desktop/jobs/{job_id}/complete", {})
                self.log(f"Job #{job_id} terminé.")
                self.app.events.put(("progress", {"percent": 100, "stage": "complete", "message": "Terminé"}))
            except Exception as exc:
                self.log(f"Échec validation finale job #{job_id}: {exc}")
                self.api.post(f"/internal/analysis/desktop/jobs/{job_id}/fail", {"error": str(exc)[:400]})
        else:
            error = proxy_error or f"stems_python_exit_{return_code}"
            self.log(f"Job #{job_id} en échec: {error}")
            try:
                self.api.post(f"/internal/analysis/desktop/jobs/{job_id}/fail", {"error": error})
            except Exception as exc:
                self.log(f"Impossible de publier l'échec: {exc}")

        self.current_job = None
        self.app.events.put(("job", None))


    def _run_chord_job(self, job: dict) -> None:
        """Exécute un job d'accords via ``analysis/chord_timeline_analysis.py``.

        Args:
            job: Dictionnaire job de ``kind == "chords"``.
        """
        assert self.api is not None
        assert self.engine_python is not None

        job_id = int(job["job_id"])
        song = job.get("song") or {}
        paths = job.get("paths") or {}
        request = job.get("request") or {}

        self.current_job = {
            "job_id": job_id,
            "song_id": job.get("song_id"),
            "kind": "chords",
            "title": song.get("title"),
            "artist": song.get("artist"),
            "progress": 1,
            "stage": "queued",
        }
        self.app.events.put(("job", self.current_job.copy()))
        self.log(f"Job accords #{job_id} pris: {song.get('artist')} — {song.get('title')}")

        command = [
            self.engine_python,
            str(self.root / "analysis" / "chord_timeline_analysis.py"),
            "--audio", str(paths["source"]),
            "--level", str(request.get("level") or "intermediate"),
            "--time-signature", str(request.get("time_signature") or "auto"),
            "--progress-file", str(paths["progress_file"]),
            "--output", str(paths["result_file"]),
        ]
        for stem_path in (paths.get("harmony_stems") or []):
            if stem_path:
                command.extend(["--stem", str(stem_path)])
        if paths.get("drums"):
            command.extend(["--drums", str(paths["drums"])])

        progress_path = Path(str(paths["progress_file"]))
        result_path = Path(str(paths["result_file"]))
        progress_path.parent.mkdir(parents=True, exist_ok=True)
        try:
            progress_path.unlink(missing_ok=True)
            result_path.unlink(missing_ok=True)
        except Exception:
            pass

        env = os.environ.copy()
        env["PYTHONUTF8"] = "1"
        env["PYTHONIOENCODING"] = "utf-8"
        self.log("Commande CHORDS lancée.")

        proc = subprocess.Popen(
            command,
            cwd=str(self.root),
            env=env,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            encoding="utf-8",
            errors="replace",
            bufsize=1,
            creationflags=WINDOWS_NO_WINDOW if os.name == "nt" else 0,
        )
        self.current_process = proc

        output_queue: queue.Queue[str | None] = queue.Queue()
        def _reader() -> None:
            if proc.stdout is None:
                output_queue.put(None)
                return
            try:
                for line in proc.stdout:
                    output_queue.put(line.rstrip())
            finally:
                output_queue.put(None)
        threading.Thread(target=_reader, daemon=True).start()

        last_progress = -1
        last_db_update = 0.0
        last_job_heartbeat = 0.0

        while proc.poll() is None:
            if self.stop_event.is_set():
                proc.terminate()
                break

            while True:
                try:
                    line = output_queue.get_nowait()
                except queue.Empty:
                    break
                if line:
                    self.log("[CHORDS] " + line)

            current = self._read_progress(progress_path)
            if current:
                pct = int(current.get("percent", 0))
                self.current_job["progress"] = pct
                self.current_job["stage"] = current.get("stage")
                self.current_job["message"] = current.get("message")
                self.app.events.put(("progress", current))
                now = time.monotonic()
                if pct != last_progress and now - last_db_update >= 0.5:
                    try:
                        self.api.post(
                            f"/internal/analysis/desktop/jobs/{job_id}/progress",
                            {"progress": pct},
                            timeout=10,
                        )
                    except Exception as exc:
                        self.log(f"Progression accords non publiée: {exc}")
                    last_progress = pct
                    last_db_update = now

            now = time.monotonic()
            if now - last_job_heartbeat >= HEARTBEAT_SECONDS:
                try:
                    self._send_heartbeat("busy")
                except Exception as exc:
                    self.log(f"Heartbeat accords impossible: {exc}")
                last_job_heartbeat = now

            time.sleep(0.25)

        return_code = proc.wait()
        self.current_process = None

        if return_code == 0 and result_path.is_file():
            try:
                self.api.post(f"/internal/analysis/desktop/jobs/{job_id}/complete", {}, timeout=20)
                self.log(f"Job accords #{job_id} terminé.")
                self.app.events.put(("progress", {"percent": 100, "stage": "complete", "message": "Accords terminés"}))
            except Exception as exc:
                self.log(f"Échec validation accords #{job_id}: {exc}")
                try:
                    self.api.post(f"/internal/analysis/desktop/jobs/{job_id}/fail", {"error": str(exc)[:400]})
                except Exception:
                    pass
        else:
            error = f"chords_python_exit_{return_code}"
            self.log(f"Job accords #{job_id} en échec: {error}")
            try:
                self.api.post(f"/internal/analysis/desktop/jobs/{job_id}/fail", {"error": error})
            except Exception as exc:
                self.log(f"Impossible de publier l'échec accords: {exc}")

        self.current_job = None
        self.app.events.put(("job", None))

    @staticmethod
    def _read_progress(path: Path) -> dict | None:
        """Lit un fichier de progression JSON écrit par le script d'analyse.

        Args:
            path: Chemin du fichier de progression.

        Returns:
            Dictionnaire de progression, ou ``None`` si absent/illisible.
        """
        try:
            if not path.is_file():
                return None
            data = json.loads(path.read_text(encoding="utf-8"))
            return data if isinstance(data, dict) else None
        except Exception:
            return None


class LocalServerMonitor:
    """Surveille périodiquement la vivacité du serveur local EZScore.

    Attributs:
        app: Application hôte recevant les événements ``server_status``.
        stop_event: Événement d'arrêt de la boucle.
        thread: Thread de surveillance (ou ``None`` avant le démarrage).
    """

    def __init__(self, app: "WorkerWindow"):
        """Initialise le moniteur.

        Args:
            app: Application hôte exposant la file ``events``.
        """
        self.app = app
        self.stop_event = threading.Event()
        self.thread: threading.Thread | None = None

    def start(self) -> None:
        """Démarre le thread de surveillance (idempotent)."""
        if self.thread and self.thread.is_alive():
            return
        self.stop_event.clear()
        self.thread = threading.Thread(
            target=self._loop,
            name="local-server-monitor",
            daemon=True,
        )
        self.thread.start()

    def stop(self) -> None:
        """Demande l'arrêt du thread de surveillance."""
        self.stop_event.set()

    def _loop(self) -> None:
        """Boucle de sondage : publie ``server_status`` toutes les 2 s."""
        while not self.stop_event.is_set():
            alive, pid = local_server_alive()
            self.app.events.put(("server_status", {
                "alive": alive,
                "pid": pid,
                "url": local_server_url(),
            }))
            self.stop_event.wait(2.0)


class WorkerWindow:
    """Fenêtre principale tkinter du worker desktop EZScore.

    Attributs:
        root: Fenêtre tkinter principale.
        events: File d'événements consommée par :meth:`_drain_events`.
        engine: Moteur WorkerEngine piloté par les boutons.
        server_monitor: Moniteur de vivacité du serveur local.
    """

    def __init__(self):
        """Construit la fenêtre, le moteur et démarre la surveillance serveur."""
        self.root = tk.Tk()
        self.root.title("EZScore Analysis Worker")
        self.root.geometry("1120x760")
        self.root.minsize(900, 620)
        self.events: queue.Queue[tuple[str, object]] = queue.Queue()
        self.engine = WorkerEngine(self)

        self.status_var = tk.StringVar(value="ARRÊTÉ")
        self.url_var = tk.StringVar(value="—")
        self.python_var = tk.StringVar(value="—")
        self.cuda_var = tk.StringVar(value="—")
        self.job_var = tk.StringVar(value="Aucun")
        self.stage_var = tk.StringVar(value="—")
        self.txrx_var = tk.StringVar(value="—")
        self.server_var = tk.StringVar(value="Vérification…")
        self.progress_var = tk.DoubleVar(value=0)
        self.server_monitor = LocalServerMonitor(self)

        self._build()
        self.root.after(100, self._drain_events)
        self.root.protocol("WM_DELETE_WINDOW", self._on_close)
        self.server_monitor.start()

    def _build(self):
        """Construit l'interface graphique (boutons, infos, job, console)."""
        style = ttk.Style()
        try:
            style.theme_use("vista")
        except Exception:
            pass

        top = ttk.Frame(self.root, padding=12)
        top.pack(fill="x")

        ttk.Label(top, text="EZScore Analysis Worker", font=("Segoe UI", 18, "bold")).grid(row=0, column=0, sticky="w")
        ttk.Label(top, text=f"{APP_VERSION} · STEMS + CHORDS", foreground="#666").grid(row=1, column=0, sticky="w")

        buttons = ttk.Frame(top)
        buttons.grid(row=0, column=1, rowspan=2, sticky="e")
        ttk.Button(buttons, text="Démarrer", command=self._start).pack(side="left", padx=4)
        ttk.Button(buttons, text="Pause / Reprendre", command=self._toggle_pause).pack(side="left", padx=4)
        ttk.Button(buttons, text="Annuler job", command=self.engine.cancel_current).pack(side="left", padx=4)
        ttk.Button(buttons, text="Ouvrir EZScore", command=self._open_ezscore).pack(side="left", padx=4)
        ttk.Button(buttons, text="Ouvrir logs", command=self._open_logs).pack(side="left", padx=4)
        top.columnconfigure(0, weight=1)

        info = ttk.LabelFrame(self.root, text="Connexion / Runtime", padding=10)
        info.pack(fill="x", padx=12, pady=(0, 10))
        rows = [
            ("État", self.status_var),
            ("API EZScore", self.url_var),
            ("Python STEM", self.python_var),
            ("CUDA / GPU", self.cuda_var),
            ("Serveur local", self.server_var),
            ("Canal", self.txrx_var),
        ]
        for i, (label, var) in enumerate(rows):
            ttk.Label(info, text=label, width=14).grid(row=i, column=0, sticky="w", pady=2)
            ttk.Label(info, textvariable=var).grid(row=i, column=1, sticky="w", pady=2)
        info.columnconfigure(1, weight=1)

        job = ttk.LabelFrame(self.root, text="Job courant", padding=10)
        job.pack(fill="x", padx=12, pady=(0, 10))
        ttk.Label(job, text="Chanson", width=14).grid(row=0, column=0, sticky="w")
        ttk.Label(job, textvariable=self.job_var).grid(row=0, column=1, sticky="w")
        ttk.Label(job, text="Étape", width=14).grid(row=1, column=0, sticky="w")
        ttk.Label(job, textvariable=self.stage_var).grid(row=1, column=1, sticky="w")
        self.progress = ttk.Progressbar(job, maximum=100, variable=self.progress_var)
        self.progress.grid(row=2, column=0, columnspan=2, sticky="ew", pady=(8, 2))
        job.columnconfigure(1, weight=1)

        console_box = ttk.LabelFrame(self.root, text="Console temps réel", padding=8)
        console_box.pack(fill="both", expand=True, padx=12, pady=(0, 12))
        self.console = tk.Text(
            console_box,
            wrap="none",
            bg="#0a0d10",
            fg="#d1f7d9",
            insertbackground="white",
            font=("Consolas", 10),
        )
        yscroll = ttk.Scrollbar(console_box, orient="vertical", command=self.console.yview)
        xscroll = ttk.Scrollbar(console_box, orient="horizontal", command=self.console.xview)
        self.console.configure(yscrollcommand=yscroll.set, xscrollcommand=xscroll.set)
        self.console.grid(row=0, column=0, sticky="nsew")
        yscroll.grid(row=0, column=1, sticky="ns")
        xscroll.grid(row=1, column=0, sticky="ew")
        console_box.rowconfigure(0, weight=1)
        console_box.columnconfigure(0, weight=1)

    def _start(self):
        """Démarre le moteur worker s'il n'est pas déjà en cours."""
        if self.engine.running:
            return
        self._append("Démarrage du worker desktop…")
        self.engine.start()

    def _toggle_pause(self):
        """Inverse l'état pause / reprise du moteur."""
        self.engine.pause(not self.engine.paused)

    def _open_ezscore(self):
        """Ouvre le catalogue EZScore dans le navigateur par défaut."""
        webbrowser.open(browser_url(project_root()) + "/fr/catalog")

    def _open_logs(self):
        """Ouvre le dossier ``var/log`` dans l'explorateur de fichiers."""
        path = project_root() / "var" / "log"
        path.mkdir(parents=True, exist_ok=True)
        os.startfile(str(path))

    def _append(self, text: str):
        """Ajoute une ligne à la console temps réel.

        Args:
            text: Ligne à afficher.
        """
        self.console.insert("end", text.rstrip() + "\n")
        self.console.see("end")

    def _drain_events(self):
        """Consume la file d'événements et met à jour l'interface (toutes les 100 ms)."""
        while True:
            try:
                kind, payload = self.events.get_nowait()
            except queue.Empty:
                break

            if kind in ("log", "engine_log"):
                self._append(str(payload))
            elif kind == "status":
                self.status_var.set(str(payload))
            elif kind == "txrx":
                self.txrx_var.set(str(payload))
            elif kind == "server_status":
                data = payload if isinstance(payload, dict) else {}
                if data.get("alive"):
                    pid = data.get("pid")
                    self.server_var.set(
                        f"ACTIF · 127.0.0.1:8501" + (f" · PID {pid}" if pid else "")
                    )
                else:
                    self.server_var.set("ARRÊTÉ · 127.0.0.1:8501")
            elif kind == "connection_config":
                data = payload if isinstance(payload, dict) else {}
                self.url_var.set(str(data.get("url", "—")))
                self.python_var.set(str(data.get("python", "—")))
                caps = data.get("capabilities") or {}
                if caps.get("cuda"):
                    self.cuda_var.set(str(caps.get("gpu") or "CUDA"))
                else:
                    self.cuda_var.set("CUDA indisponible")
            elif kind == "job":
                if payload:
                    self.job_var.set(
                        f"#{payload.get('job_id')} · {payload.get('artist') or ''} — {payload.get('title') or ''}"
                    )
                else:
                    self.job_var.set("Aucun")
                    self.stage_var.set("—")
                    self.progress_var.set(0)
            elif kind == "progress":
                data = payload if isinstance(payload, dict) else {}
                self.progress_var.set(float(data.get("percent", 0)))
                self.stage_var.set(
                    f"{data.get('stage') or '—'} · {data.get('message') or ''} · {data.get('percent', 0)} %"
                )
            elif kind == "error":
                messagebox.showerror("EZScore Analysis Worker", str(payload))

        self.root.after(100, self._drain_events)

    def _on_close(self):
        """Gère la fermeture de la fenêtre : annulation du job puis arrêt."""
        if self.engine.current_process and self.engine.current_process.poll() is None:
            if not messagebox.askyesno(
                "EZScore Analysis Worker",
                "Une analyse est en cours. Fermer l'application et demander l'arrêt du processus ?",
            ):
                return
            self.engine.cancel_current()

        self.engine.request_stop()
        self.server_monitor.stop()
        self.root.destroy()

    def run(self):
        """Démarre automatiquement le worker puis lance la boucle tkinter."""
        self.root.after(400, self._start)
        self.root.mainloop()


if __name__ == "__main__":
    WorkerWindow().run()
