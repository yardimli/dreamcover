# DreamCover

DreamCover is a Laravel workspace for creating cover art, editing images, drawing vectors and publishing illustrated stories. You can use hosted image models or [run ComfyUI on a second Windows PC](#run-comfyui-on-a-second-windows-pc) for Local Studio images and videos.

| Where you work | Where the job runs | Where results appear |
| --- | --- | --- |
| Image prompts, image edits, layer separation and story illustrations | Laravel processes the shared fal.ai queue while a signed-in browser page is open | Gallery or the tool that submitted the job |
| Local Studio | A Windows GPU worker polls a Visual Story Game (VSG) hub and runs ComfyUI | The project's own gallery |
| Vector Studio | A dedicated Laravel worker runs Python on the application host | Version history in the vector project |

## Features

### Images and covers

- **Image prompts** — Write prompts or generate them with OpenRouter. Save templates and settings, upload and mix source images, compare model pricing, adjust model parameters and queue multiple variations.
- **Prompt dictionary** — Search reusable words and descriptions by category, preview AI-generated entries before saving, rewrite descriptions and generate example images.
- **Image editors** — Crop and save images, apply prompt-based transformations and check generation status. In Image Editor Pro, draw rectangles over one image and give each area its own instructions alongside a general prompt.
- **FLUX Kontext** — Use the Basic or LoRA workflow for image variations and review render history at `/kontext-basic` or `/kontext-lora`.
- **Photoshop workspace** — Work with layered PSD files in the browser, separate artwork into layers, run generative edits or image-to-image transformations on selected layers, and revisit or download earlier results.
- **Gallery** — Search your prompts and notes, sort by creation or update date, inspect source images, annotate results and upscale selected images with Replicate.
- **Render queue** — Monitor waiting, running, retrying and failed jobs. Cancel, requeue or remove jobs and clear failed entries in bulk.

### Local Studio

Create separate projects for uploads and generated media. Generate batches from text, edit with one to four ordered references, or use an image as the first frame of a video. Engines can also support a last frame and additional references. The hub supplies available models, resolutions, aspect ratios and video controls.

Track queue position, cancel jobs, preview results, upscale images and download a project ZIP. Each user can have one active video across projects. Local Studio keeps its own assets separate from the main Gallery. OpenRouter prompt assistance and Replicate upscaling can incur provider charges. Sending references to a vision model is opt-in.

### Third-party video rendering

Connect an AI agent or a regular HTTP client to the [Local Studio worker](#run-comfyui-on-a-second-windows-pc). Each account has **one active video** across MCP, HTTP and the browser. A second submission gets a conflict instead of a place in a backlog. Other users can submit their own videos to the shared ComfyUI worker.

1. Deploy the application with Local Studio enabled, run `php artisan migrate`, rebuild the frontend with `npm run build` and restart the Local Studio queue worker. Serve DreamCover over HTTPS and forward the Authorization header. Allow enough request space for base64 uploads (at least 28 MiB for a 20 MiB frame, plus overhead).
2. In **Admin → Users & stats**, select **Allow access** for each approved account. Access starts disabled. **Disable & revoke** invalidates the current key. Already submitted jobs continue.
3. Open **Create → Third-party rendering** or visit `/rendering` on your DreamCover site. Sign in and create a key. Copy it once into the client's secret store. Replacing it disconnects all clients using the old key.
4. Give the agent the public `/rendering` URL for instructions. Configure the key as `Authorization: Bearer <rendering-key>` for the endpoints below. Keep your login password and VSG relay token private.

| Interface | Path on your DreamCover host |
| --- | --- |
| Public guide and key management | `/rendering` |
| [MCP Streamable HTTP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports) with a custom bearer header | `/api/render/v1/mcp` |
| Plain HTTP API | `/api/render/v1` |

Start with `video_status` (no ID) or `GET /queue`. Use `video_catalog` to choose an engine, `upload_frame` to supply the first frame, and `render_video` to submit one prompt. Save the ID and poll `video_status` every 10 seconds. Download the completed MP4 using the same bearer header. A paused transfer still occupies the slot. Use `resume_video` or `cancel_video` and wait for a terminal status. Reuse the original request UUID after a network timeout to avoid duplicate renders.

Uploads and results appear in the user's **Third-party rendering** project in Local Studio. The key cannot read other projects. If a browser video is using the slot elsewhere, the queue reports busy without disclosing that video's details. See the public guide for HTTP examples and the tool arguments.

### Cartoon Studio

Open **Create → Cartoon Studio** at [dreamcover.art/cartoon-studio](https://dreamcover.art/cartoon-studio). Each private episode has a corresponding Local Studio project. Deleting that project removes the board. The cast and scene artwork come from local H3, MOSS or Ideogram workflows. Only the optional story writer uses OpenRouter. Review the draft before appending scenes.

1. Set the title, story idea and art direction. Generate or upload character and location references in **Cast & sets**.
2. Select up to four references per scene. Create an opening frame and write the movement and dialogue. Set 5–15 seconds, voice, delay and optional local fan sounds. Switch cues occur two seconds into the scene.
3. Generate speech, listen and render the H3 video. Regenerate media after edits. One active video is allowed across the account. **Watch** plays available clips in order. Use **Download film** when all clips are ready.

Run migrations, enable Local Studio and Voice Studio and keep the Windows voice worker's render.py and worker.py current. The scene worker mixes sound with NumPy and SoundFile, then produces matching H.264/AAC MP4 clips. Install FFmpeg at /opt/dreamcover-ffmpeg/ffmpeg or on the web process PATH. Exports concatenate local clips in episode order without re-encoding and remove temporary files after the response.

### Voice Studio

Use the [agent skill](public/skills/dreamcover-rendering/SKILL.md) and [live voice examples](https://dreamcover.art/rendering#voices). Run the voice API migration and enable Voice Studio before creating a voice-enabled key. Older keys keep video-only permissions. A voice-enabled agent can use all saved profiles without receiving recordings or transcripts. Use `voice_catalog`, optionally `create_voice` with explicit consent, then `render_speech`. Poll `voice_status` and pass the completed speech ID and an API video ID to `dub_video`. Poll the new job with `voice_status` and download with the same bearer key.


Open **Create → Voice Studio** to audition Qwen3-TTS voices, save recordings you have permission to clone and script multi-speaker dialogue. Download a WAV, replace an MP4 soundtrack or use experimental MiniMax H3 video generation to animate speech. The original video stays intact. See the [Windows worker and setup guide](voice/README.md).

### Vector Studio

Start with a sample or describe artwork with up to four reference images. Review generated Python before approving it. Edit paths, nodes, fills, strokes, transforms and layer order, then save a version or branch from an earlier one. Export SVG, EPS and PNG, inspect the EPS proof or download a ZIP with source and scene files. Verify S3 backups before clearing local copies.

See the [Vector Studio guide](vector/README.md) for Python dependencies, script review, storage, export limits and worker setup.

### Story Studio

- Write a story manually or use the AI wizard to draft content, identify characters and places, and develop descriptions.
- Clone stories, insert pages, rewrite passages and generate illustrations using reusable character and location references.
- Create page-linked vocabulary entries and quizzes. Review the illustrated reader or text-only view.
- Choose fonts, wallpapers, logos and stickers for PDF export.

### Accounts and administration

Users have individual galleries and projects. Administrators can create accounts, inspect usage statistics, impersonate a user and return to their own account, and manage upscale settings. The LLM prompts screen lets you edit the instructions used by AI tools.

## Set up the web app

For a fresh installation, use PHP 8.1 or later compatible with Laravel 10, Composer, MySQL, Node.js and npm. Enable PHP's MySQL driver, GD with JPEG, PNG and WebP support, and ZIP. Give the web process write access to `storage/` and `bootstrap/cache/`. For a hosted installation, serve only `public/`.

From the repository root in PowerShell, create a local configuration if one does not already exist.

```powershell
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
composer install
npm install
npm run build
```

Create an empty MySQL database and set the `DB_*` values in `.env`. Set `APP_URL=http://127.0.0.1:8000` for the development server below. **Replace the example line `FAL_INPUT_IMAGE_FORMAT=base64 or url` with `FAL_INPUT_IMAGE_FORMAT=base64` or `FAL_INPUT_IMAGE_FORMAT=url` before running Artisan.** Remove the sample `OUTPUT_DIR` line to use `storage/app/public/images` for local Gallery output.

Run the following once on a new installation. Keep the existing application key when upgrading.

```powershell
php artisan key:generate
php artisan migrate --seed
php artisan db:seed --class=UpscaleModelSeeder
php artisan storage:link
php artisan user:add
php artisan serve
```

Open [DreamCover](http://127.0.0.1:8000) and sign in. Public registration is disabled. The `user:add` command creates a regular account. To grant the first administrator access on a fresh database, run `php artisan tinker` and enter the following with the account's actual email.

```php
App\Models\User::where('email', 'admin@example.com')->update(['is_admin' => true]);
```

### Configure the tools you use

| Feature | Configuration on the DreamCover host |
| --- | --- |
| Prompt writing and AI-assisted text | Set `OPEN_ROUTER_API_KEY` and choose an available `OPEN_ROUTER_MODEL`. |
| Hosted rendering | Set `FAL_API_KEY`. Optionally set `FAL_KEY_FOR_STORY` for story renders. Keep a signed-in page open for queue processing. |
| S3 image output and vector backups | Set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION` and `AWS_BUCKET`. Replace the sample `AWS_CLOUDFRONT_URL` with your distribution URL or clear it to use S3 URLs for rendered images. |
| Upscaling | Set `REPLICATE_API_TOKEN` and configure the upscale model and user settings. Local Studio requires Replicate to reach a temporary signed HTTPS URL on DreamCover. |
| Story PDFs | Point `PYTHON_EXECUTABLE_PATH` to a Python environment with `requests`, `weasyprint` and WeasyPrint's native dependencies. Laravel invokes [the PDF renderer](python/storybook-html2pdf.py). |
| Vector Studio | Follow the [host setup](vector/README.md#host-setup) and keep `php artisan vector:work` running in a separate terminal or service. |

Keep credentials out of version control. After configuration changes, run `php artisan config:clear` and restart affected workers.

## Run ComfyUI on a second Windows PC

Keep DreamCover on the web host and use the Windows GPU machine for rendering. This setup also requires the **Visual Story Game hub and its matching worker checkout**. The hub can run on an existing VSG server. This repository contains the DreamCover integration. The VSG hub, `worker/video_worker.py`, ComfyUI installation, models and custom nodes are separate dependencies.

```text
DreamCover web host  ── submits jobs ──>  VSG hub  <── polls ──  Windows worker
                                                                      │
                                                               local ComfyUI
                                                                      │
DreamCover project   <── downloads ────  CloudFront / S3  <── uploads ─┘
```

The Windows worker initiates the connection. Keep ComfyUI local to that PC. No inbound Windows service, port forwarding or shared Windows drive is required.

### 1. Prepare the VSG hub

On the **VSG server**, follow the [hub deployment instructions](docs/local-studio.md#1-visual-story-game-hub). Once the hub is migrated and running, issue a DreamCover relay token from the VSG application directory.

```sh
php artisan videos:token relay dreamcover-art
```

Store the token only in DreamCover's server environment. Reissuing it rotates the secret. Record the hub URL, output bucket folder and CloudFront hostname. The Windows worker uses its own credential.

### 2. Start ComfyUI and the worker on Windows

1. Install or update ComfyUI on the GPU PC. Use the workflows, models and custom nodes required by the VSG checkout's `comfyui/` directory. Start ComfyUI with your installation's launcher and verify a matching workflow renders locally.
2. In the VSG worker configuration, set `VIDEO_SERVER_URL` to the hub URL. Configure the worker credential and S3 output settings using the same bucket and folder as the hub. Make sure the worker can reach the local ComfyUI instance.
3. Open PowerShell in the **VSG checkout root**. With Python installed, create the virtual environment if needed, install the worker dependencies and start polling.

```powershell
if (-not (Test-Path worker\.venv\Scripts\python.exe)) { py -m venv worker\.venv }
worker\.venv\Scripts\python.exe -m pip install -r worker\requirements.txt
worker\.venv\Scripts\python.exe worker\video_worker.py
```

Keep ComfyUI and the worker running together. If the PC already renders VSG jobs, update and restart that worker to serve both sites from the same queue.

### 3. Connect DreamCover

On the **DreamCover host**, replace the example values below in `.env`. Use the hub's exact folder and a CloudFront URL without the folder. Leave `LOCAL_STUDIO_GROUP` empty on Windows. For separate Linux web and queue users, follow the [shared storage instructions](docs/local-studio.md#shared-storage-on-ubuntu).

```dotenv
APP_URL=https://dreamcover.example.com
LOCAL_STUDIO_ENABLED=true
LOCAL_STUDIO_HUB_URL=https://hub.example.com
LOCAL_STUDIO_RELAY_TOKEN=replace-with-hub-relay-token
LOCAL_STUDIO_BUCKET_FOLDER=comfyui
LOCAL_STUDIO_CLOUDFRONT_URL=https://example.cloudfront.net
LOCAL_STUDIO_GROUP=
```

Allow 20 MiB per upload plus overhead and enough total request space for all references and frames. From the DreamCover root, run the dedicated synchronization worker.

```sh
php artisan config:clear
php artisan migrate
php artisan queue:work local-studio --queue=local-studio --sleep=2 --timeout=300 --tries=0
```

Keep the last command running under a service manager or in a dedicated terminal. It uses the `local_studio_queue` database table independently of `QUEUE_CONNECTION`. DreamCover verifies each downloaded file's SHA-256 hash and saves a local project copy. This transfer requires no additional AWS write credentials on DreamCover. Deleting a project leaves shared bucket objects intact.

### 4. Verify the connection

Open **Create → Local Studio**, create a project and submit one text-to-image prompt. Check that the Windows worker claims the job and the result opens in the project gallery. Use it as the first frame of a short video, then download the project ZIP.

| Symptom | What to check |
| --- | --- |
| Local Studio is missing or the model list fails | Check the feature flag, cached configuration, hub URL and relay token. The model catalog is cached for five minutes. |
| A job stays queued | Check the DreamCover synchronization process, Windows worker log, worker credential and hub connectivity. Confirm ComfyUI can run the selected workflow. |
| Rendering finished but the result is missing | Check the bucket folder, CloudFront URL and local storage permissions. **Resume** checks the existing remote job. **Retry** starts a new render after failure or cancellation. |
| An older Python launcher gets a 404 | The scripts in `python/start-*.bat` call legacy endpoints such as `/api/prompts/pending` that are absent from [the current API routes](routes/api.php). Use the VSG worker for Local Studio. |

See the [full Local Studio deployment and smoke test](docs/local-studio.md) for hub upgrades, service shutdown timing, storage permissions and multi-user checks.
