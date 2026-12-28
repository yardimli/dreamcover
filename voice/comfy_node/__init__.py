"""Keep model dependencies and private voice samples outside ComfyUI."""
import re
import subprocess
from pathlib import Path

import comfy.model_management as mm

ROOT = Path((Path(__file__).parent / "runtime.txt").read_text(encoding="utf-8-sig").strip())


class DreamCoverDialogue:
    @classmethod
    def INPUT_TYPES(cls):
        return {"required": {"ticket": ("STRING", {"default": ""})}}

    RETURN_TYPES = ()
    FUNCTION = "speak"
    OUTPUT_NODE = True
    CATEGORY = "audio/DreamCover"

    def speak(self, ticket):
        if not re.fullmatch("[0-9a-f]{32}", ticket):
            raise ValueError("Expected a DreamCover voice job ticket.")
        job = ROOT / "jobs" / ticket
        if not (job / "job.json").is_file():
            raise ValueError("Voice job expired.")
        mm.unload_all_models()
        mm.soft_empty_cache()
        subprocess.run([str(ROOT / "venv/Scripts/python.exe"), "-I", str(ROOT / "speak.py"), str(job)],
                       cwd=ROOT, timeout=1200, check=True)
        return {"ui": {"text": ["Dialogue ready"]}, "result": ()}


NODE_CLASS_MAPPINGS = {"DreamCoverDialogue": DreamCoverDialogue}
NODE_DISPLAY_NAME_MAPPINGS = {"DreamCoverDialogue": "DreamCover • Qwen3 Dialogue"}
