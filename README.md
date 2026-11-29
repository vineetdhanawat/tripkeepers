# TripKeepers — Photo Dedup Service

**TripKeepers** is a fast, single-file PHP photo deduplication service designed for culling trip and burst photos. No database or external APIs required.

## Screenshots

### Duplicate Grouping, Sharpness Scoring & Bulk Actions
![TripKeepers Duplicate Groups](docs/main-groups.png)

### Lightbox Preview & Side-by-Side Keeper Comparison
![TripKeepers Side-by-Side Comparison Lightbox](docs/lightbox-compare.png)

## Features

- **Exact & Near-Duplicate Grouping:**
  - **MD5** for exact copies
  - **Colour Histogram** (64-bin RGB) for same-scene / re-framed shots
  - **dHash** (64-bit difference hash) for same-shot copies
  - **pHash** (64-bit 2D DCT perceptual hash)
  - **EXIF Burst Mode:** Groups photos taken within 30 seconds at a looser visual threshold
- **Smart Keeper Suggestion & Sharpness Scoring:**
  - Computes 2D Laplacian variance to measure edge sharpness and focus
  - Automatically suggests the highest-resolution, sharpest photo in each group as the **Keeper**
- **Fast Batched Parallel Upload & Single-Decode Processing:**
  - Multi-file batched XHR uploader with 6 parallel workers and live `MB/s` speed telemetry
  - Single-pass GD image decode + hierarchical downsampling
  - Native **HEIC / HEIF** support (via ImageMagick display copy while preserving the original `.heic` for download)
- **Full Lightbox & Side-by-Side Comparison:**
  - Keyboard & touch navigation (`←` `→`, `K` set keeper, `Space` toggle keep/delete, `C` side-by-side compare with keeper, `X` delete, `Z` zoom)
- **Soft Delete, 7-Day Trash Recovery & Instant Undo:**
  - 1-click **"Delete all checked"** across all groups with live space-saved counter
  - Inline **Undo** after any delete or clear
  - Visual **Trash recovery modal** (`View / Restore`) with per-photo restore and auto-purge after 7 days
- **Storage & Server Quota Bar:**
  - Live segmented storage usage bar with automatic cPanel / filesystem quota detection and pre-upload capacity guard
- **Direct Streaming `.zip` Export:**
  - Downloads all remaining keepers with their original filenames (`tripkeepers-YYYYMMDD-HHMMSS.zip`)

## Deployment

Drop `index.php` and `.htaccess` into any PHP 8+ web directory with `gd`, `exif`, `zip`, and (optionally, for HEIC) `imagick` extensions enabled. The runtime folders (`uploads/`, `thumbs/`, `display/`, `trash/`, `data/`) are created automatically on first load.

## License

MIT: http://vineetdhanawat.mit-license.org/
