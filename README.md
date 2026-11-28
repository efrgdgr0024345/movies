# Outdoor Cultural Movies

Home, Events, Missions and Buy Tickets for the Perth outdoor cinema project. The programme and ticket prices are examples. The ticket page lets visitors review a sample selection.

## First cPanel install

1. Download the checked [loader.php](https://github.com/efrgdgr0024345/movies/releases/latest/download/loader.php).
2. In cPanel File Manager, create a `movies` folder under the document root for `easyai.com.au` and upload `loader.php` there.
3. Open the [installer](https://easyai.com.au/movies/loader.php). Set and confirm a PIN of 6 to 12 digits, then sign in with that PIN.
4. Click **Check GitHub**, review the commit and click **Install this checked commit**.
5. Open the [site](https://easyai.com.au/movies/).

The installer uses PHP 8.2 or newer with cURL, ZIP and sessions. The server needs outbound HTTPS to `api.github.com` and `codeload.github.com`. It saves the PIN hash, sessions and installation state in an automatically selected private directory above the document root. The public repository requires no GitHub token on the host.

## Updates

Edit the website in `dist/`. To change the shared menu, edit `templates/site-header.html` and run `python3 tools/render_header.py`. Run `python3 tools/release_manifest.py` before committing. After the `cpanel-website` GitHub check passes on `main`, sign in to the existing installer, check GitHub and review the new commit. Each update installs the four static pages and their verified, commit-specific assets. A folder containing unrelated pages is preserved.

## Community stories

For an existing installation, replace the uploaded `movies/loader.php` with the [latest checked loader](https://github.com/efrgdgr0024345/movies/releases/latest/download/loader.php) to enable story sharing. Sign in with the existing PIN and install the checked website commit.

Guests use **Share your story** on Missions. Their story and optional display name are stored privately on the hosting server. Hosts publish, return, or discard submissions under **Review community stories** in the installer. Published stories appear on Missions.

The later LLM moderation follow-up is [GitHub issue #1](https://github.com/efrgdgr0024345/movies/issues/1). The repository instructions carry the reminder forward whenever we work on stories again.

## Local checks

```sh
python3 tools/release_manifest.py --check
php -l loader.php
python3 -B tests/loader_smoke.py
```

The smoke test checks first-visit setup, sign-in, release review, corrupted-file rejection, existing-file protection, installation, updates and the public routes in a temporary `/movies` folder.
