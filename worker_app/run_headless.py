#!/usr/bin/env python3
"""Lanceur HEADLESS de l'Analysis Worker EZScore (STEMS+CHORDS+LYRICS).
Stubbe tkinter pour exécuter WorkerEngine sans aucune fenêtre.
Usage : python run_headless.py
"""
from __future__ import annotations

import importlib.util
import queue
import sys
import threading
import time
import types
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def _stub_tk() -> None:
    """Stub minimal de tkinter/ttk/messagebox : widgets no-op, mainloop bloquant."""
    class _Var:
        """Variable tkinter factice : valeur conservée en mémoire (get/set)."""
        def __init__(self, value=None): self._v = value
        def get(self): return self._v
        def set(self, v): self._v = v

    class _Widget:
        """Widget tkinter factice : toute méthode est un no-op."""
        def __init__(self, *a, **k): pass
        def __getattr__(self, name):
            return lambda *a, **k: None

    class _Tk(_Widget):
        """Racine factice : ``mainloop`` bloque indéfiniment sans rien afficher."""
        def mainloop(self):
            while True:
                time.sleep(3600)

    tk = types.ModuleType("tkinter")
    tk.Tk = _Tk
    tk.StringVar = _Var
    tk.DoubleVar = _Var
    tk.BooleanVar = _Var
    tk.Text = _Widget
    ttk = types.ModuleType("tkinter.ttk")
    for w in ("Label", "Button", "Frame", "LabelFrame", "Scrollbar", "Combobox",
              "Treeview", "Style", "Progressbar", "Checkbutton", "Entry"):
        setattr(ttk, w, _Widget)
    mb = types.ModuleType("tkinter.messagebox")
    mb.showerror = mb.showwarning = mb.askyesno = lambda *a, **k: None
    fd = types.ModuleType("tkinter.filedialog")
    fd.askopenfilename = fd.askdirectory = lambda *a, **k: ""
    tk.messagebox = mb
    tk.ttk = ttk
    tk.filedialog = fd
    sys.modules["tkinter"] = tk
    sys.modules["tkinter.ttk"] = ttk
    sys.modules["tkinter.messagebox"] = mb
    sys.modules["tkinter.filedialog"] = fd


def _capability_heartbeat(stop: threading.Event) -> None:
    """Ecrit var/runtime/orchestrator/analysis-capability.json toutes les 5 s.

    En mode autonome (sans orchestrator plateforme), c'est le worker headless
    qui tient ce fichier à jour : le site EZScore le lit pour afficher la
    bannière "moteur d'analyse" (fraîcheur < 10 s requise).
    """
    import datetime as _dt
    import json as _json

    path = ROOT / "var" / "runtime" / "orchestrator" / "analysis-capability.json"
    target = (__import__("os").environ.get("EZSCORE_INSTANCE") or "local").strip().lower()
    if target in ("prod", "online"):
        target = "prod"
    elif target != "dev":
        target = "local"
    while not stop.is_set():
        try:
            path.parent.mkdir(parents=True, exist_ok=True)
            payload = {
                "schema": "ezs.analysis-capability.v1",
                "target": target,
                "available": True,
                "state": "available",
                "service_scope": "all",
                "queued": 0,
                "active_target": None,
                "error": None,
                "at": _dt.datetime.now(_dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%S+00:00"),
            }
            tmp = path.with_suffix(".json.tmp")
            tmp.write_text(_json.dumps(payload, indent=2), encoding="utf-8")
            tmp.replace(path)
        except Exception:
            pass
        stop.wait(5.0)


def main() -> int:
    """Point d'entrée headless : stub tkinter, moteur worker, heartbeat capacité.

    Charge ``ezscore_analysis_worker.pyw`` avec tkinter stubbé, instancie
    ``WorkerEngine`` avec une application factice, le démarre, puis tient
    à jour le fichier de capacité d'analyse. Boucle infinie.

    Returns:
        Code de sortie théorique (jamais atteint : boucle infinie).
    """
    _stub_tk()
    os_env = __import__("os").environ
    os_env.setdefault("EZSCORE_STEM_PYTHON", str(ROOT / ".venv-py313" / "Scripts" / "python.exe"))

    spec = importlib.util.spec_from_file_location(
        "ezscore_analysis_worker", ROOT / "worker_app" / "ezscore_analysis_worker.pyw")
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)

    # Vrai contrôleur de serveur (pas de stub) : worker_url, snapshot_desired, etc.
    sc_spec = importlib.util.spec_from_file_location(
        "server_control", ROOT / "worker_app" / "server_control.py")
    sc_mod = importlib.util.module_from_spec(sc_spec)
    sc_spec.loader.exec_module(sc_mod)
    events_q: queue.Queue = queue.Queue()
    server_control = sc_mod.ServerController(ROOT, event_sink=lambda e: events_q.put(e))
    try:
        server_control.set_worker_target("online")  # heartbeat vers 127.0.0.1:8501 (FrankenPHP autonome)
    except Exception:
        pass

    fake_app = types.SimpleNamespace(events=events_q, server_control=server_control)
    engine = mod.WorkerEngine(fake_app)
    engine.start()
    print(f"[headless] worker démarré id={engine.worker_id}", flush=True)

    stop_cap = threading.Event()
    cap_thread = threading.Thread(target=_capability_heartbeat, args=(stop_cap,), daemon=True)
    cap_thread.start()
    print("[headless] heartbeat capacité -> var/runtime/orchestrator/analysis-capability.json", flush=True)
    while True:
        time.sleep(60)


if __name__ == "__main__":
    raise SystemExit(main())
