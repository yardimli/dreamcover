"""Run one private script, grouping speakers by checkpoint."""
import gc
import json
import os
import sys
from pathlib import Path

os.environ["HF_HUB_OFFLINE"] = "1"
import numpy as np
import soundfile as sf
import torch
from qwen_tts import Qwen3TTSModel

ROOT = Path(__file__).parent


def speak(folder):
    job = json.loads((folder / "job.json").read_text(encoding="utf-8"))
    lines = job["lines"]
    clips = {}
    rate = 24000
    for clone, suffix in [(False, "CustomVoice"), (True, "Base")]:
        indices = [i for i, line in enumerate(lines) if line["voice"].startswith("sample_") == clone]
        if not indices:
            continue
        model = Qwen3TTSModel.from_pretrained(
            str(ROOT / "models" / ("Qwen3-TTS-12Hz-0.6B-" + suffix)), device_map="cuda:0",
            dtype=torch.bfloat16, attn_implementation="sdpa")
        for i in indices:
            voice = lines[i]["voice"]
            args = dict(text=lines[i]["text"], language=job["language"], max_new_tokens=720)
            if clone:
                sample, sr = sf.read(folder / ("sample-%d.wav" % int(voice[7:])), dtype="float32")
                audio, rate = model.generate_voice_clone(**args, ref_audio=(sample, sr), ref_text=job["transcripts"][voice])
            else:
                audio, rate = model.generate_custom_voice(**args, speaker=voice)
            if rate != 24000 or not np.isfinite(audio[0]).all() or len(audio[0]) < 500:
                raise ValueError("Invalid generated speech")
            clips[i] = audio[0].flatten()
        del model
        gc.collect()
        torch.cuda.empty_cache()
    parts = []
    for i, line in enumerate(lines):
        parts.extend([np.zeros(int(rate * float(line["pause"])), dtype=np.float32), clips[i]])
    sf.write(folder / "speech.wav", np.concatenate(parts), rate, subtype="PCM_16")


if __name__ == "__main__":
    speak(Path(sys.argv[1]))
