"""Détection de métrique (variante r35.2) — moteur dit « phase 2 ».

Rôle : estimer la signature temporelle (2/4, 3/4, 4/4, 6/8), la phase du
premier temps fort et une confiance, à partir de descripteurs échantillonnés
sur la grille de beats. Variante durcie de r35.1 : cohérence pondérée
0.72/0.28 (cohérence long horizon dominante) et bonus 6/8 compound.

Pipeline :
    1. prepare  : normalisation z-score des descripteurs par beat ;
    2. features : batterie (onset), basse (CQT) et harmonie (chroma CQT) ;
    3. score    : cohérence par mesure pour chaque (signature, phase) ;
    4. decide   : meilleure signature/phase ; confiance = marge avec le 2e candidat.

Entrées : ``harmonic_y`` (mix harmonique), ``bass_y`` (stem basse, optionnel),
enveloppe d'onset, frames de beats, sr, hop.
Sortie : :class:`MeterResult` (signature, phase, confiance, scores).
Modèles : librosa (CQT, chroma CQT) + cohérence cosinus par mesure.
"""
from __future__ import annotations

from dataclasses import dataclass
import numpy as np
import librosa

CANDIDATES = ("2/4", "3/4", "4/4", "6/8")

@dataclass(frozen=True)
class MeterResult:
    """Résultat de détection de métrique.

    Attributes:
        signature: signature retenue (ex. ``"4/4"``, ``"6/8"``).
        phase: position du premier temps fort dans la mesure (0-based).
        confidence: confiance dans [0, 1] (marge entre le 1er et le 2e candidat).
        scores: score brut de chaque signature candidate.
    """
    signature: str
    phase: int
    confidence: float
    scores: dict[str, float]


def _z(x: np.ndarray) -> np.ndarray:
    """Normalise un descripteur (z-score) avec protection contre l'écart-type nul.

    Args:
        x: signal 1-D.

    Returns:
        np.ndarray: signal normalisé ; inchangé si vide.
    """
    x = np.asarray(x, dtype=float)
    if x.size == 0:
        return x
    return (x - np.mean(x)) / (np.std(x) + 1e-9)


def _at_beats(feature: np.ndarray, beat_frames: np.ndarray) -> np.ndarray:
    """Échantillonne un descripteur frame-level sur la grille de beats, puis le normalise.

    Args:
        feature: descripteur frame-level (onset, basse, harmonie).
        beat_frames: indices de frames correspondant à chaque beat.

    Returns:
        np.ndarray: descripteur z-scoré aligné sur les beats (zéros si vide).
    """
    if feature.size == 0:
        return np.zeros(len(beat_frames), dtype=float)
    idx = np.clip(np.asarray(beat_frames, dtype=int), 0, len(feature) - 1)
    return _z(feature[idx])


def _bass_feature(y: np.ndarray | None, sr: int, hop: int, beat_frames: np.ndarray) -> np.ndarray:
    """Extrait l'activité des graves (CQT C1.., 36 bins) échantillonnée par beat.

    Args:
        y: signal du stem basse (ou None si indisponible).
        sr: fréquence d'échantillonnage.
        hop: hop_length utilisé pour le CQT.
        beat_frames: frames des beats.

    Returns:
        np.ndarray: énergie grave + 0.75 * delta positif, z-scoré par beat.
    """
    if y is None or len(y) == 0:
        return np.zeros(len(beat_frames), dtype=float)
    cqt = np.abs(librosa.cqt(y=y, sr=sr, hop_length=hop,
                             fmin=librosa.note_to_hz("C1"), n_bins=36, bins_per_octave=12))
    low = np.mean(cqt[:24], axis=0)
    change = np.r_[0.0, np.maximum(0.0, np.diff(low))]
    return _at_beats(low + 0.75 * change, beat_frames)


def _harmony_change(y: np.ndarray, sr: int, hop: int, beat_frames: np.ndarray) -> np.ndarray:
    """Mesure le changement harmonique (distance cosinus entre chromas CQT voisins).

    Args:
        y: signal harmonique (mix ou stems harmoniques).
        sr: fréquence d'échantillonnage.
        hop: hop_length utilisé pour le chroma.
        beat_frames: frames des beats.

    Returns:
        np.ndarray: changement harmonique z-scoré, aligné sur les beats.
    """
    chroma = librosa.feature.chroma_cqt(y=y, sr=sr, hop_length=hop)
    if chroma.shape[1] < 2:
        return np.zeros(len(beat_frames), dtype=float)
    chroma /= np.maximum(np.linalg.norm(chroma, axis=0, keepdims=True), 1e-9)
    delta = np.zeros(chroma.shape[1], dtype=float)
    delta[1:] = 1.0 - np.sum(chroma[:, 1:] * chroma[:, :-1], axis=0)
    return _at_beats(delta, beat_frames)


def _coherence(signal: np.ndarray, period: int, phase: int) -> float:
    """Score une phase métrique : 0.72 * cohérence long horizon + 0.28 * accent au temps fort.

    La cohérence long horizon domine délibérément : le matériel syncopé
    (reggae) ne doit pas forcer le temps 1.

    Args:
        signal: descripteur z-scoré aligné sur les beats.
        period: période candidate en beats (2, 3, 4 ou 6).
        phase: décalage de phase testé (0..period-1).

    Returns:
        float: score de la phase ; -1e6 si le signal est trop court.
    """
    n = len(signal)
    if n < period * 3:
        return -1e6
    bars = [signal[start:start + period] for start in range(phase, n - period + 1, period)]
    if len(bars) < 3:
        return -1e6
    matrix = np.vstack(bars)
    profile = np.mean(matrix, axis=0)
    pnorm = np.linalg.norm(profile) + 1e-9
    consistency = np.mean([
        np.dot(row, profile) / ((np.linalg.norm(row) + 1e-9) * pnorm)
        for row in matrix
    ])
    pos = (np.arange(n) - phase) % period
    down = signal[pos == 0]
    rest = signal[pos != 0]
    accent = float(np.mean(down) - np.mean(rest)) if down.size and rest.size else 0.0
    # Accent is deliberately capped: syncopated/reggae material must not force beat 1.
    accent = float(np.clip(accent, -1.0, 1.0))
    return float(0.72 * consistency + 0.28 * accent)


def detect_meter(*, harmonic_y: np.ndarray, bass_y: np.ndarray | None,
                 onset: np.ndarray, beat_frames: np.ndarray,
                 sr: int, hop: int) -> MeterResult:
    """Détecte la signature, la phase du premier temps fort et la confiance.

    Pipeline : prepare (z-score par beat) → features (batterie/basse/harmonie
    fusionnés 0.62/0.25/0.13) → score par phase → decide (meilleur candidat).

    Args:
        harmonic_y: signal harmonique (mix ou stems harmoniques).
        bass_y: stem basse optionnel (None = dérivé de l'harmonie).
        onset: enveloppe d'onset du signal rythmique (batterie ou mix).
        beat_frames: frames des beats détectés.
        sr: fréquence d'échantillonnage.
        hop: hop_length des descripteurs librosa.

    Returns:
        MeterResult: signature retenue, phase, confiance et scores par candidat.
    """
    beat_frames = np.asarray(beat_frames, dtype=int)
    # Phase prepare : garde-fou sur une grille de beats trop courte (moins de 8 beats).
    if len(beat_frames) < 8:
        return MeterResult("4/4", 0, 0.0, {"4/4": 0.0})

    # Phase features : descripteurs par beat (batterie, basse, changement harmonique).
    drums = _at_beats(onset, beat_frames)
    bass = _bass_feature(bass_y, sr, hop, beat_frames)
    harmony = _harmony_change(harmonic_y, sr, hop, beat_frames)

    fused = 0.62 * drums + 0.25 * bass + 0.13 * harmony
    # Phase score : pour chaque signature, meilleure phase (fusion + signaux bruts).
    periods = {"2/4": 2, "3/4": 3, "4/4": 4, "6/8": 6}
    best: dict[str, tuple[float, int]] = {}

    for sig, period in periods.items():
        candidates = []
        for phase in range(period):
            score = (
                0.50 * _coherence(fused, period, phase)
                + 0.30 * _coherence(drums, period, phase)
                + 0.13 * _coherence(bass, period, phase)
                + 0.07 * _coherence(harmony, period, phase)
            )
            if sig == "4/4":
                score += 0.02
            if sig == "6/8":
                pos = (np.arange(len(drums)) - phase) % 6
                compound = drums[(pos == 0) | (pos == 3)]
                other = drums[(pos != 0) & (pos != 3)]
                if compound.size and other.size:
                    score += 0.16 * float(np.clip(np.mean(compound) - np.mean(other), -1.0, 1.0))
            candidates.append((float(score), phase))
        best[sig] = max(candidates, key=lambda item: item[0])

    # Phase decide : vainqueur + confiance = marge avec le second candidat.
    ordered = sorted(best.items(), key=lambda item: item[1][0], reverse=True)
    signature, (top, phase) = ordered[0]
    second = ordered[1][1][0] if len(ordered) > 1 else top
    confidence = float(np.clip(0.5 + top - second, 0.0, 1.0))
    return MeterResult(signature, int(phase), confidence,
                       {sig: round(value[0], 5) for sig, value in best.items()})
