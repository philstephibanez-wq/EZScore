#!/usr/bin/env python3
"""Détection de métrique (variante r35.1) — moteur dit « phase 1 ».

Rôle : estimer la signature temporelle (2/4, 3/4, 4/4, 6/8), la phase du
premier temps fort et une confiance, à partir de descripteurs échantillonnés
sur la grille de beats.

Pipeline :
    1. prepare  : normalisation z-score des descripteurs par beat ;
    2. features : activité basse (CQT) et changement harmonique (chroma CQT) ;
    3. score    : cohérence long horizon + accentuation pour chaque phase candidate ;
    4. decide   : meilleure signature/phase ; confiance = marge avec le 2e candidat.

Entrées : ``rhythm_y`` (batterie ou mix), ``harmonic_y`` (mix harmonique),
``bass_y`` (stem basse, optionnel), enveloppe d'onset, frames de beats, sr, hop.
Sortie : :class:`MeterResult` (signature, phase, confiance, scores, sources).
Modèles : librosa (CQT, chroma CQT) + heuristiques de cohérence par mesure.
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
        sources: provenance des descripteurs utilisés (rhythm/bass/harmony).
    """
    signature: str
    phase: int
    confidence: float
    scores: dict[str, float]
    sources: dict[str, str]

def _z(x):
    """Normalise un descripteur (z-score) avec protection contre l'écart-type nul.

    Args:
        x: signal 1-D (tableau numpy ou assimilable).

    Returns:
        np.ndarray: signal normalisé (moyenne 0, écart-type 1) ; inchangé si vide.
    """
    x=np.asarray(x,dtype=float)
    return x if x.size==0 else (x-np.mean(x))/(np.std(x)+1e-9)

def _sample(feature, beat_frames):
    """Échantillonne un descripteur frame-level sur la grille de beats, puis le normalise.

    Args:
        feature: descripteur frame-level (onset, basse, harmonie).
        beat_frames: indices de frames correspondant à chaque beat.

    Returns:
        np.ndarray: descripteur z-scoré, aligné sur les beats (zéros si vide).
    """
    if len(feature)==0 or len(beat_frames)==0: return np.zeros(len(beat_frames))
    return _z(feature[np.clip(np.asarray(beat_frames,dtype=int),0,len(feature)-1)])

def _bass_activity(y,sr,hop,beat_frames):
    """Extrait l'activité des graves (CQT C1.., 36 bins) échantillonnée par beat.

    Args:
        y: signal du stem basse (ou None si indisponible).
        sr: fréquence d'échantillonnage.
        hop: hop_length utilisé pour le CQT.
        beat_frames: frames des beats.

    Returns:
        np.ndarray: énergie grave + 0.75 * delta positif, z-scoré par beat.
    """
    if y is None or len(y)==0: return np.zeros(len(beat_frames))
    cqt=np.abs(librosa.cqt(y=y,sr=sr,hop_length=hop,fmin=librosa.note_to_hz("C1"),n_bins=36,bins_per_octave=12))
    low=np.mean(cqt[:24],axis=0)
    delta=np.r_[0.0,np.maximum(0.0,np.diff(low))]
    return _sample(low+0.75*delta,beat_frames)

def _harmonic_change(y,sr,hop,beat_frames):
    """Mesure le changement harmonique (distance cosinus entre chromas CQT voisins).

    Args:
        y: signal harmonique (mix ou stems harmoniques).
        sr: fréquence d'échantillonnage.
        hop: hop_length utilisé pour le chroma.
        beat_frames: frames des beats.

    Returns:
        np.ndarray: changement harmonique z-scoré, aligné sur les beats.
    """
    chroma=librosa.feature.chroma_cqt(y=y,sr=sr,hop_length=hop)
    if chroma.shape[1]<2: return np.zeros(len(beat_frames))
    chroma/=np.maximum(np.linalg.norm(chroma,axis=0,keepdims=True),1e-9)
    d=np.zeros(chroma.shape[1]);d[1:]=1.0-np.sum(chroma[:,1:]*chroma[:,:-1],axis=0)
    return _sample(d,beat_frames)

def _phase_score(signal,period,phase):
    """Score une phase métrique : 0.35 * accent au temps fort + 0.65 * cohérence long horizon.

    Args:
        signal: descripteur z-scoré aligné sur les beats.
        period: période candidate en beats (2, 3, 4 ou 6).
        phase: décalage de phase testé (0..period-1).

    Returns:
        float: score de la phase ; -1e6 si le signal est trop court.
    """
    n=len(signal)
    if n<period*3:return -1e6
    pos=(np.arange(n)-phase)%period
    down=signal[pos==0]; other=signal[pos!=0]
    accent=float(np.mean(down)-np.mean(other)) if down.size and other.size else 0.0
    accent=float(np.clip(accent,-1.25,1.25))
    bars=[signal[s:s+period] for s in range(phase,n-period+1,period)]
    if len(bars)<3:return -1e6
    matrix=np.vstack(bars);profile=np.mean(matrix,axis=0);den=np.linalg.norm(profile)+1e-9
    consistency=float(np.mean([np.dot(row,profile)/((np.linalg.norm(row)+1e-9)*den) for row in matrix]))
    # Long-horizon coherence dominates immediate accent: reggae/syncopation safe.
    return 0.35*accent+0.65*consistency

def _six_eight_bonus(rhythm,phase):
    """Bonus 6/8 : accent sur les positions 0 et 3 (deux pulsations ternaires par mesure).

    Args:
        rhythm: descripteur rythmique z-scoré aligné sur les beats.
        phase: décalage de phase testé.

    Returns:
        float: bonus dans [-0.18, 0.18], nul si le signal est trop court.
    """
    if len(rhythm)<18:return 0.0
    pos=(np.arange(len(rhythm))-phase)%6
    strong=rhythm[(pos==0)|(pos==3)];rest=rhythm[(pos!=0)&(pos!=3)]
    if not strong.size or not rest.size:return 0.0
    return float(np.clip(np.mean(strong)-np.mean(rest),-1.0,1.0))*0.18

def detect_meter(*, rhythm_y, harmonic_y, bass_y, sr, hop, onset, beat_frames):
    """Détecte la signature, la phase du premier temps fort et la confiance.

    Pipeline : prepare (z-score par beat) → features (rythme/basse/harmonie
    fusionnés 0.62/0.25/0.13) → score par phase → decide (meilleur candidat).

    Args:
        rhythm_y: signal rythmique (stem batterie ou mix), ou None.
        harmonic_y: signal harmonique (mix ou stems harmoniques).
        bass_y: stem basse optionnel (None = dérivé de l'harmonie).
        sr: fréquence d'échantillonnage.
        hop: hop_length des descripteurs librosa.
        onset: enveloppe d'onset du signal rythmique.
        beat_frames: frames des beats détectés.

    Returns:
        MeterResult: signature retenue, phase, confiance et scores par candidat.
    """
    beat_frames=np.asarray(beat_frames,dtype=int)
    # Phase prepare : garde-fou sur une grille de beats trop courte (moins de 8 beats).
    if beat_frames.size<8:
        return MeterResult("4/4",0,0.0,{"4/4":0.0},{"rhythm":"mix","bass":"unavailable","harmony":"mix"})
    # Phase features : descripteurs par beat (rythme, basse, changement harmonique).
    rhythm=_sample(onset,beat_frames)
    bass=_bass_activity(bass_y,sr,hop,beat_frames)
    harmony=_harmonic_change(harmonic_y,sr,hop,beat_frames)
    fused=0.62*rhythm+0.25*bass+0.13*harmony
    # Phase score : pour chaque signature, meilleure phase (fusion + signaux bruts).
    periods={"2/4":2,"3/4":3,"4/4":4,"6/8":6}
    best={}
    for sig,period in periods.items():
        candidate=(-1e9,0)
        for phase in range(period):
            score=(0.50*_phase_score(fused,period,phase)+0.28*_phase_score(rhythm,period,phase)+0.14*_phase_score(bass,period,phase)+0.08*_phase_score(harmony,period,phase))
            if sig=="6/8":score+=_six_eight_bonus(rhythm,phase)
            if sig=="4/4":score+=0.025
            if score>candidate[0]:candidate=(float(score),phase)
        best[sig]=candidate
    # Phase decide : vainqueur + confiance = marge avec le second candidat.
    ordered=sorted(best.items(),key=lambda kv:kv[1][0],reverse=True)
    sig,(top,phase)=ordered[0];second=ordered[1][1][0] if len(ordered)>1 else top
    return MeterResult(sig,int(phase),float(np.clip(0.5+(top-second),0.0,1.0)),{k:round(v[0],5) for k,v in best.items()},{"rhythm":"drums_or_mix","bass":"bass_stem" if bass_y is not None else "derived_from_harmony","harmony":"harmony_stems_or_mix"})
