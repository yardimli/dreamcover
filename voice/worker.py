"""Outbound-only Windows worker, separate from the VSG worker."""
import logging
import os
import re
import secrets
import shutil
import threading
import time
from pathlib import Path

import requests
from dotenv import load_dotenv
load_dotenv(Path(__file__).with_name(".env"))
from render import BadMedia, ROOT, image_video, speech, video

BASE = os.environ["DREAMCOVER_URL"].rstrip("/") + "/api/voice-worker"
if not BASE.startswith("https://"):
    raise ValueError("DREAMCOVER_URL must use HTTPS")
HEADERS = {"Authorization": "Bearer " + os.environ["VOICE_WORKER_TOKEN"],
           "Accept": "application/json", "User-Agent": "DreamCoverVoice/1.0"}


def call(path, job=None, method="POST", **kwargs):
    headers = HEADERS.copy()
    if job:
        headers["X-Voice-Claim"] = job["token"]
    result = requests.request(method, BASE + "/" + path, headers=headers,
                              timeout=(10, 120), allow_redirects=False, **kwargs)
    if not 200 <= result.status_code < 300:
        raise RuntimeError("Worker HTTP " + str(result.status_code))
    return result


def heartbeat(stop, job):
    while not stop.wait(25):
        try:
            call(str(job["id"]), job, data={"status": "running"})
        except Exception:
            logging.exception("Heartbeat failed")


def process(job):
    folder = ROOT / "jobs" / secrets.token_hex(16)
    folder.mkdir(parents=True)
    stop = threading.Event()
    threading.Thread(target=heartbeat, args=(stop, job), daemon=True).start()
    path = str(int(job["id"]))
    try:
        for key in job["inputs"]:
            if not re.fullmatch(r"video|audio|sample_\d+|frame_[0-4]", key):
                raise ValueError("Unexpected media role")
            with call(path + "/" + key, job, "GET", stream=True) as response, (folder / key).open("wb") as out:
                for chunk in response.iter_content(1024 * 1024):
                    out.write(chunk)
                    if out.tell() > 100 * 1024 * 1024:
                        raise BadMedia("media")
        if job["mode"] == "speech":
            result = speech(folder, job["data"])
        elif job["mode"] == "images":
            result = image_video(folder, job["data"])
        else:
            result = video(folder, job["mode"], job["data"]["direction"])
        for attempt in range(3):
            try:
                with result.open("rb") as file:
                    call(path, job, files={"output": file}, data={"status": "completed"})
                logging.info("Completed job %s", path)
                return
            except requests.RequestException:
                if attempt == 2:
                    raise
                time.sleep(5)
    except Exception as error:
        logging.exception("Failed job %s", path)
        code = str(error) if isinstance(error, BadMedia) else "render"
        call(path, job, data={"status": "failed", "code": code})
    finally:
        stop.set()
        shutil.rmtree(folder)


if __name__ == "__main__":
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    logging.info("DreamCover Voice Studio online")
    while True:
        try:
            r = call("claim")
            if r.status_code == 200:
                job = r.json()
                logging.info("Claimed %s job %s", job["mode"], job["id"])
                process(job)
                continue
        except Exception:
            logging.exception("Worker connection failed")
        time.sleep(10)
