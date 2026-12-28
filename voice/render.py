"""Local-only ComfyUI workflows. No user-supplied URLs or workflow graphs."""
import json
import os
import re
import secrets
import shutil
import subprocess
import time
import wave
from pathlib import Path

import imageio_ffmpeg
import requests

ROOT = Path(__file__).resolve().parent
COMFY = Path(os.getenv("COMFY_DIR", r"E:\ComfyUI_windows_portable\ComfyUI"))
URL = "http://127.0.0.1:8188"


class BadMedia(Exception):
    pass


def ff(*args):
    result = subprocess.run([imageio_ffmpeg.get_ffmpeg_exe(), "-nostdin", "-y", "-hide_banner",
                             *map(str, args)], capture_output=True, timeout=150)
    if result.returncode:
        raise BadMedia("media")
    return result.stderr.decode(errors="replace")


def duration(path):
    info = ff("-protocol_whitelist", "file", "-i", path, "-t", "0.01", "-f", "null", "-")
    match = re.search(r"Duration: (\d+):(\d+):(\d+(?:\.\d+)?)", info)
    if not match:
        raise BadMedia("media")
    h, m, s = map(float, match.groups())
    return h * 3600 + m * 60 + s


def submit(graph):
    res = requests.post(URL + "/prompt", json={"prompt": graph}, timeout=60)
    if not res.ok:
        print("ComfyUI rejected workflow", list(res.json().get("node_errors", {})), flush=True)
    res.raise_for_status()
    pid = res.json()["prompt_id"]
    for _ in range(1800):
        time.sleep(2)
        response = requests.get(URL + "/history/" + pid, timeout=30)
        response.raise_for_status()
        record = response.json().get(pid)
        if record:
            if not record["status"]["completed"]:
                raise RuntimeError("ComfyUI rendering failed. See ComfyUI console.")
            return record["outputs"]
    raise TimeoutError("ComfyUI timed out")


def speech(folder, data):
    for key in data["transcripts"]:
        if not re.fullmatch(r"sample_\d+", key):
            raise BadMedia("media")
        path = folder / ("sample-" + key[7:] + ".wav")
        ff("-protocol_whitelist", "file", "-i", folder / key, "-t", 31, "-vn", "-ar", 24000, "-ac", 1, path)
        with wave.open(str(path), "rb") as audio:
            if not 3 <= audio.getnframes() / audio.getframerate() <= 30:
                raise BadMedia("short")
    (folder / "job.json").write_text(json.dumps(data), encoding="utf-8")
    submit({"1": {"class_type": "DreamCoverDialogue", "inputs": {"ticket": folder.name}}})
    return folder / "speech.wav"


def workflow(ticket, seconds, width, height, direction, images=None):
    graph = json.loads((ROOT / "video_minimax_h3_r2v_api.json").read_text(encoding="utf-8"))
    graph = {k: v for k, v in graph.items() if v["class_type"] not in ("LoadImage", "ResolutionSelector", "VAEDecodeAudio")}
    ref = graph["136"]["inputs"]
    for key in list(ref):
        if key.startswith("ref_") and "." in key:
            del ref[key]
    graph["dc_audio"] = {"class_type": "LoadAudio", "inputs": {"audio": ticket + ".wav"}}
    ref.update({"width": width, "height": height})
    if images:
        # The first frame is a guide, so Picture 1 starts with the first extra reference.
        ref["ref_audios.ref_audio_0"] = ["dc_audio", 0]
        for i, path in enumerate(images):
            node = f"frame_{i}"
            graph[node] = {"class_type": "LoadImage", "inputs": {"image": path.name}}
            if i:
                ref[f"ref_images.ref_image_{i-1}"] = [node, 0]
        graph["guide"] = {"class_type": "MiniMaxH3AddGuide", "inputs": {
            "positive": ["136", 0], "latent": ["136", 1], "image": ["frame_0", 0],
            "vae": ["119", 0], "frame_idx": 0}}
        graph["126"]["inputs"]["conditioning"] = ["guide", 0]
        graph["138"]["inputs"]["value"] = direction
    else:
        graph["dc_video"] = {"class_type": "LoadVideo", "inputs": {"file": ticket + ".mp4"}}
        graph["dc_frames"] = {"class_type": "GetVideoComponents", "inputs": {"video": ["dc_video", 0]}}
        ref.update({"ref_videos.ref_video_0": ["dc_frames", 0],
                    "ref_video_audios.ref_video_audio_0": ["dc_audio", 0]})
        graph["138"]["inputs"]["value"] = (
            "Recreate <Video 1> faithfully with <Audio 1> as its synchronized dialogue. "
            "Keep characters, composition, background and motion. Animate only the speaking person's "
            "mouth naturally to the exact syllables and pauses of the audio. No subtitles. " + direction)
    graph["132"]["inputs"]["value"] = seconds
    graph["129"]["inputs"]["noise_seed"] = secrets.randbits(48)
    graph["146"]["inputs"]["value"] = True
    graph["144"]["inputs"]["value"] = 4
    graph["130"]["inputs"]["audio"] = ["dc_audio", 0]
    graph["92"]["inputs"].update({"filename_prefix": "video/dc_" + ticket, "format": "mp4",
                                    "format.codec": "h264", "codec": "h264"})
    return graph


def video(folder, mode, direction):
    source = folder / "video"
    audio = folder / "audio"
    seconds = duration(source)
    if not (0 < seconds <= 120) or (mode == "h3" and not 5 <= seconds <= 15.15):
        raise BadMedia("length")
    if duration(audio) > seconds + .05:
        raise BadMedia("length")
    track = folder / "track.wav"
    ff("-protocol_whitelist", "file", "-i", audio, "-vn", "-af", "apad", "-t", seconds, "-ar", 32000, "-ac", 2, track)
    if mode == "h3":
        token = folder.name
        movie = COMFY / "input" / (token + ".mp4")
        sound = movie.with_suffix(".wav")
        try:
            meta = ff("-protocol_whitelist", "file", "-i", source, "-an", "-vf",
                      "fps=24,scale=960:960:force_original_aspect_ratio=decrease:force_divisible_by=2",
                      "-t", seconds, "-pix_fmt", "yuv420p", "-c:v", "libx264", "-crf", 16, movie)
            match = re.search(r"Video: h264[^\n]*?, (\d+)x(\d+)\b", meta.split("Output #")[-1])
            if not match:
                raise BadMedia("media")
            w, h = map(int, match.groups())
            width, height = 32 * round(w / 32), 32 * round(h / 32)
            if min(width, height) < 192:
                raise BadMedia("media")
            shutil.copyfile(track, sound)
            submit(workflow(token, seconds, width, height, direction))
            source = next((COMFY / "output/video").glob("dc_" + token + "*.mp4"))
        finally:
            movie.unlink(missing_ok=True)
            sound.unlink(missing_ok=True)
    result = folder / "final.mp4"
    ff("-protocol_whitelist", "file", "-i", source, "-i", track, "-map", "0:v:0", "-map", "1:a:0",
       "-map_metadata", "-1", "-c:v", "copy", "-c:a", "aac", "-b:a", "160k", "-t", seconds, "-movflags", "+faststart", result)
    if mode == "h3":
        source.unlink()
    return result


def scene_audio(folder, data, sound):
    """Mix the local speech and a motor, air and switch foley track."""
    import numpy as np
    import soundfile as sf

    rate = 32000
    seconds = int(data["seconds"])
    raw = folder / "audio"
    if raw.exists():
        if duration(raw) > seconds + .05:
            raise BadMedia("length")
        ff("-protocol_whitelist", "file", "-i", raw, "-vn", "-af", "apad",
           "-t", seconds, "-ar", rate, "-ac", 2, sound)
    else:
        sf.write(sound, np.zeros((rate * seconds, 2)), rate)
    effect = data.get("effect", "none")
    if effect == "none":
        return
    speech, _ = sf.read(sound, always_2d=True)
    t = np.arange(len(speech)) / rate
    rng = np.random.default_rng(881)
    bed = np.convolve(rng.normal(size=len(t)), np.ones(96) / 96, "same") * .014
    after = np.maximum(t - 2, 0)
    for motor, hz, blades, level in [("ceiling", 42, 4, .052), ("desk", 97, 3, .045)]:
        if effect == motor + "_on":
            speed = 1 - np.exp(-after / (1.4 if motor == "ceiling" else .64))
        elif effect == motor + "_off":
            speed = np.maximum(0, 1 - after / (6.8 if motor == "ceiling" else 5.2)) ** 1.3
        elif effect == "both" or (motor == "ceiling" and effect.startswith("desk")):
            speed = np.ones_like(t)
        else:
            continue
        phase = 2 * np.pi * np.cumsum(hz * speed) / rate
        air = np.convolve(rng.normal(size=len(t)), np.ones(22) / 6, "same")
        bed += level * speed ** .7 * (.55 * np.sin(phase) + .25 * np.sin(phase * 2)
                + air * (.62 + .27 * np.sin(phase / 15 * blades)))
    if effect.endswith(("_on", "_off")):
        for click in [2, 2.07]:
            dt = t - click
            bed += .12 * np.exp(-np.maximum(dt, 0) * 145) * (dt >= 0) * np.sin(dt * 5400)
    bed *= np.minimum(1, np.minimum(t, seconds - t) * 14)
    sf.write(sound, np.clip(speech + bed[:, None], -.99, .99), rate)


def image_video(folder, data):
    seconds = int(data["seconds"])
    if not 5 <= seconds <= 15:
        raise BadMedia("length")
    token = folder.name
    sound = COMFY / "input" / (token + ".wav")
    images = []
    try:
        scene_audio(folder, data, sound)
        for i, frame in enumerate(sorted(folder.glob("frame_*"))):
            path = COMFY / "input" / f"{token}_{i}.png"
            images.append(path)
            ff("-protocol_whitelist", "file", "-i", frame, "-frames:v", 1, path)
        if not 1 <= len(images) <= 5:
            raise BadMedia("media")
        graph = workflow(token, seconds, 1056, 608, data["prompt"], images)
        if "seed" in data:
            graph["129"]["inputs"]["noise_seed"] = data["seed"]
        submit(graph)
        source = next((COMFY / "output/video").glob("dc_" + token + "*.mp4"))
        result = folder / "final.mp4"
        ff("-protocol_whitelist", "file", "-i", source, "-i", sound, "-map", "0:v:0", "-map", "1:a:0",
           "-map_metadata", "-1", "-vf", "crop=1056:594", "-c:v", "libx264", "-crf", 15, "-preset", "fast", "-pix_fmt", "yuv420p",
           "-c:a", "aac", "-b:a", "160k", "-t", seconds, "-movflags", "+faststart", result)
        source.unlink()
        return result
    finally:
        for file in [sound, *images]:
            file.unlink(missing_ok=True)
