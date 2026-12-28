# Voice Studio

Visit **Create → Voice Studio** at `/voice-studio`. The library is private to the signed-in user. Only upload a recording you own or have permission to clone. Use 3–30 seconds of clean speech and an accurate transcript. Saving creates a reusable sample profile. It does not train a model. Preview a line before building a longer script.

Each script supports 12 lines, one language setting, a speaker and a pause before each line. Download the WAV or select it directly in Voice to video. You can also supply a speech file. The MP4 output replaces all original sound. Shorter speech is padded with silence. Trim longer speech first.

- **Replace soundtrack** copies the existing video stream. It leaves mouth movements unchanged.
- **H3 lip sync** uses 5–15 seconds of video at 24 fps plus the new speech as paired references for MiniMax H3. Describe which character speaks and when. This creates new frames, so identities, scene details and timing can change. The worker uses the supplied audio for the final mix. This is experimental, without guaranteed phoneme alignment.

## Windows GPU worker

Keep the existing VSG worker running. This separate outbound worker talks directly to DreamCover over HTTPS. It does not send voice samples through the shared video hub or its S3 bucket. Use a trusted local ComfyUI installation on 127.0.0.1:8188 with the H3 Reference v2 workflow dependencies. Keep the local input and output directories private. The worker stages the video and dialogue temporarily there while generating with H3. Use one worker process.

1. Create a private runtime folder such as `E:\DreamCoverVoice` with a Python 3.12 virtual environment named `venv`. Install compatible CUDA versions of PyTorch and torchaudio. Install `voice/requirements.txt` there. The tested configuration uses CUDA 12.8 wheels for PyTorch and torchaudio 2.8.0.
2. Copy `worker.py`, `render.py`, `speak.py` and `start-voice-worker.bat` to the runtime folder. Copy `comfyui/video_minimax_h3_r2v_api.json` from the visual-story-game repository alongside them. Set `COMFY_DIR` in the worker environment if ComfyUI uses a different directory from the default in render.py.
3. Download the complete [CustomVoice](https://huggingface.co/Qwen/Qwen3-TTS-12Hz-0.6B-CustomVoice) and [Base](https://huggingface.co/Qwen/Qwen3-TTS-12Hz-0.6B-Base) repositories including speech_tokenizer under `models/` in the runtime folder, retaining the exact model directory names. Models run offline after installation.
4. Install `comfy_node/__init__.py` as `ComfyUI/custom_nodes/dreamcover_dialogue/__init__.py`. Beside it, create `runtime.txt` containing just the full path to the private runtime folder. Restart ComfyUI when idle. Verify the DreamCoverDialogue node loads.
5. Create a random 32-byte hex token. Put `DREAMCOVER_URL=https://dreamcover.art` and `VOICE_WORKER_TOKEN` in the private runtime's .env. Put only the SHA-256 hex digest of the token string in Laravel's `VOICE_WORKER_SHA256`. Never share the worker token with clients.
6. Run `php artisan migrate --force`, set `VOICE_STUDIO_ENABLED=true`, rebuild frontend assets and refresh Laravel config. Start the Windows batch file. The page shows the worker as online after its next poll.

## Operations

Allow up to 52 MiB plus multipart overhead through PHP and the HTTPS proxy. Monitor disk space. The server keeps recordings and results under private Laravel storage until users delete them. It rejects new media when under 1 GiB of free space or when a user already holds 512 MiB. Users can cancel queued work. A worker that stops reporting for five minutes leaves its job eligible for cleanup. Inspect the worker console and ComfyUI history if a render fails.

Web voice jobs stay private. The render_with_audio tool uses this worker with a video key and accepts supplied audio and uploaded image IDs. Restart the worker after updating render.py and worker.py. The other voice creation and dubbing tools require an explicitly voice-enabled key. A video dub shares the user's existing one-video limit. Speech previews use only the Voice Studio slot. Run `php vendor/phpunit/phpunit/phpunit --filter VoiceStudioTest` with the isolated test database to verify the web and worker routes.
