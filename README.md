# TripKeepers — Photo & Video Dedup Service

**TripKeepers** is a lightweight, zero-database photo and video deduplication service built for culling trip photos and short trip videos. Photos are processed on the server with fast previews and resumable `.zip` downloads, while videos are fingerprinted **100% locally in the browser** with zero upload.

## Screenshots

### Photos Tab (Server-Side) — Tabs, Quota Bar & Mixed-Drop Upload
![TripKeepers Photos Tab](docs/photos-tab.png)

### Videos Tab (100% Local · Zero Upload) — Folder Trash, Burst, Trimmed Clips & Live Photos
![TripKeepers Videos Tab](docs/videos-tab.png)

### Duplicate Grouping, Sharpness Scoring & Bulk Actions
![TripKeepers Duplicate Groups](docs/main-groups.png)

### Lightbox Preview & Side-by-Side Keeper Comparison
![TripKeepers Side-by-Side Comparison Lightbox](docs/lightbox-compare.png)

## Features

### Photos Tab (Server-Side)
- **Exact & Near-Duplicate Grouping:**
  - **MD5** for exact copies
  - **Colour Histogram** (64-bin RGB) for same-scene / re-framed shots
  - **dHash** (64-bit difference hash) for same-shot copies
  - **pHash** (64-bit 2D DCT perceptual hash)
  - **EXIF Burst Mode:** Groups photos taken within 30 seconds at a looser visual threshold
- **Smart Keeper Suggestion & Sharpness Scoring:**
  - Computes 2D Laplacian variance to measure edge sharpness and focus
  - Automatically suggests the highest-resolution, sharpest photo in each group as the **Keeper**
- **Fast Upload, Parallel Processing & Unified Progress Bar:**
  - Unified 3-stage progress bar (`1. Uploading` → `2. Previews & Hashing` → `3. Grouping`) with live `MB/s` speed and ETA
  - 6 parallel batched upload workers + 2 parallel sharded processing workers with single-pass hierarchical `1600px → 400px` preview generation
  - Native **HEIC / HEIF / HIF** support via ImageMagick (originals preserved untouched for download)
- **Instant Lightbox & Side-by-Side Comparison:**
  - Hover and adjacent-group preloading for zero-lag first clicks and group jumps
  - Keyboard & touch navigation (`←` `→` photo, `↑` `↓` or `[` `]` switch group, `K` set keeper, `Space` toggle keep/delete, `C` side-by-side compare with keeper, `X` delete now, `Z` zoom)
  - Frozen group numbering on delete (`Regroup` re-clusters on demand) + browsable Singles gallery
- **Soft Delete, 7-Day Trash Recovery & Instant Undo:**
  - 1-click **"Delete all checked"** across all groups with live space-saved counter and inline **Undo**
  - Visual **Trash recovery modal** (`View / Restore`) with fast 400px thumbnails (including HEIC previews) and auto-purge after 7 days
- **Storage & Server Quota Bar:**
  - Live segmented storage bar tracking uploads, previews, exports, and trash with automatic cPanel / filesystem quota detection
- **Resumable Static `STORE` `.zip` Export:**
  - Builds a cached uncompressed `STORE` archive in `exports/` served directly with `Content-Length` and `Accept-Ranges: bytes` for reliable multi-hundred-MB downloads (preserving original filenames)
- **Hardened Backend:**
  - Per-session CSRF validation on all POST actions, `session_regenerate_id(true)` on login, atomic `state.json` writes under `flock()`, and locked concurrent ZIP builds

### Videos Tab (100% Local · Zero Upload)
- **Mixed-Drop Routing:**
  - Drop a mixed camera-roll folder of photos and videos on the Photos tab — images upload to the server while videos scan locally in the Videos tab in parallel
- **Memory-Safe Streaming Fingerprinter (Handles 10+ GB):**
  - Streams directly from disk via `File` / `FileSystemDirectoryHandle` (2 parallel hardware decoders, revoking `blob:` URLs after each clip) so memory stays flat
  - Fast partial SHA-256 (192 KB) for exact copies, MP4/MOV `mvhd` creation-time parser, and 6-frame `dHash` / `pHash` / 64-bin colour + Laplacian sharpness sampling
- **4 Duplicate Detectors:**
  - Exact copies, compressed/re-encoded copies, trimmed/overlapping clips, and multi-take bursts (within 3 minutes)
- **Dedicated Live Photos Group:**
  - Automatically groups `< 3.5s` iPhone Live Photo `.MOV` companions into a separate pre-checked section at the top for 1-click bulk cleanup (toggleable)
- **Synced Side-by-Side Video Player:**
  - 4-frame filmstrip cards + local `<video>` comparison player with linked play/pause, seek scrub bar, and keyboard shortcuts (`Space`, `←` `→`, `↑` `↓`, `K`, `M`, `C`, `X`)
- **Safe Local Trash (Zero Re-Downloading):**
  - **Chrome / Edge Desktop:** Open a folder (`showDirectoryPicker`) to move duplicates directly into `_TripKeepers_Trash/` with inline **Undo**
  - **All Browsers:** Export a 1-click `.ps1` (Windows) or `.sh` (macOS/Linux) script that moves checked duplicates into `_TripKeepers_Trash/`

## Deployment

Drop `index.php`, `video-dedup.js`, and `.htaccess` into any PHP 8+ web directory with `gd`, `exif`, and (optionally, for HEIC) `imagick` extensions enabled. Runtime folders (`uploads/`, `thumbs/`, `display/`, `trash/`, `exports/`, `data/`) are created automatically on first load.

## License

MIT: http://vineetdhanawat.mit-license.org/
