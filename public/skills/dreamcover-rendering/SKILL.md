---
name: dreamcover-rendering
description: Render DreamCover videos, save permitted voice samples, create multi-speaker dialogue and dub completed videos with ComfyUI using DreamCover MCP or HTTP.
---

# DreamCover rendering

Connect by Streamable HTTP at https://dreamcover.art/api/render/v1/mcp. Use the client's secret store for the Authorization bearer header. A local client needs no public host or local certificate. Keep the remote URL on HTTPS. Never put keys in chat, URLs, scripts or logs.

Direct the owner to https://dreamcover.art/rendering#key to sign in and create a key. Voice access is optional and covers all saved voices. If voice tools are missing, have the owner opt in, replace the key in the client and reconnect. Replacing a key disconnects other clients.

## Make one video

1. Call video_status without an ID. Wait while busy. One video slot is shared with the browser and dubbing.
2. Read video_catalog for engine, version and parameter requirements. Use upload_frame with raw base64 PNG, JPEG or WebP up to 20 MiB. Use the returned frame_id as first in render_video. Supply prompt, engine, version, parameters and request_id. Use a fresh UUID per operation and reuse it only for identical retries.
3. Save the returned id. Poll video_status with id every 10 seconds. Use resume_video for a paused transfer. After cancel_video wait for confirmation. Continue only when status is completed.

## Generate directly from images and a soundtrack

For a new H3 video with supplied audio, check video_status and use upload_frame as above. Call render_with_audio (POST /voice/images) with request_id, name, first, references, seconds (5-15), prompt, optional seed and raw base64 in base64. Use WAV, MP3 or FLAC up to 12 MiB that fits the duration. HTTP also accepts multipart audio. In the prompt, <Picture 1> through <Picture 4> refer to extra images in order, excluding the first frame. <Audio 1> is the supplied track. Identify the speaker and timing. Poll voice_status with the returned ID and download the MP4 with the bearer header. This uses the video slot and requires no voice-library permissions. Lip timing is approximate.

## Create dialogue and use it with video

1. Read voice_catalog. Check online and busy. Choose a speaker or a profile's voice ID. Never infer permission to clone. Require explicit permission for that voice and sample before create_voice. Supply request_id, name, exact transcript, consent true and raw base64 of clean single-speaker WAV, MP3 or FLAC (3–30 seconds, up to 12 MiB). Prefer multipart HTTP with sample for large files. Keep recordings out of chat. Alternatively have the owner save a profile in Voice Studio.
2. Call render_speech with request_id, name, language and 1–12 lines. Each line needs voice, text (up to 350 characters) and pause (0–15 seconds of silence before the line). Example line follows.

   ```json
   {"voice":"Aiden","text":"Come on, let's play!","pause":0.5}
   ```

3. Save the speech id as track_id. Poll voice_status with id every 10 seconds until finished. On failure report the error. Check that the WAV fits the clip. Shorter audio is padded.
4. Wait for both slots to clear. Call dub_video with a new request_id, name, video_id from render_video and track_id from render_speech. Use mode dub to keep frames and replace audio (up to 120 seconds). Use h3 only when regeneration is wanted (5–15 seconds). Include direction describing the speaker, position and timing. H3 can change the scene and mouth timing is approximate.
5. Poll voice_status with the new dub id. For any completed result download the WAV or MP4 from download_url using the same bearer header only on https://dreamcover.art. Return the local file. Leave the original intact.

## HTTP fallback

Use https://dreamcover.art/api/render/v1 with the same bearer header. GET /queue, /catalog and /videos/{id}. POST /frames, /videos and /videos/{id}/cancel or /resume. GET /voice/catalog and /voice/jobs/{id}. POST /voice/profiles, /voice/speech and /voice/dub with the corresponding arguments. Use JSON except for multipart uploads. On conflict check the active job before retrying.
