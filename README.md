# Movies by Kindness

Movies by Kindness is a Perth film-and-food sharing project. Friends bring a picnic and a film to a public place, and people passing by can stop and join for free. The website includes picnic ideas, community stories and a short guide to planning a film picnic. The existing bookings and guest pass pages support separately ticketed screenings. The booking demo uses example films, venues and prices.

## First cPanel install

1. Download the checked [loader.php](https://github.com/efrgdgr0024345/movies/releases/latest/download/loader.php).
2. In cPanel File Manager, create a `movies` folder under the document root for `easyai.com.au` and upload `loader.php` there.
3. Open the [installer](https://easyai.com.au/movies/loader.php). Set and confirm a PIN of 6 to 12 digits, then sign in with that PIN.
4. Click **Check GitHub**, review the commit and click **Install this checked commit**.
5. Open the [site](https://easyai.com.au/movies/).

The installer uses PHP 8.2 or newer with cURL, ZIP and sessions. The server needs outbound HTTPS to `api.github.com` and `codeload.github.com`. It saves the PIN hash, sessions and installation state in an automatically selected private directory above the document root. The public repository requires no GitHub token on the host.

## Updates

For sites serving a loader older than v1.3.0, replace `movies/loader.php` once through cPanel File Manager using the [latest checked loader](https://github.com/efrgdgr0024345/movies/releases/latest/download/loader.php). Keep using your existing installer PIN.

With v1.3.0 or newer, **Install this checked commit** compares the running installer file to the checksum in the reviewed GitHub commit. If the installer changes, it saves the previous copy in private storage as `loader-previous.php`, replaces the installer and reloads the review page. Click **Install this checked commit** again to finish the website update. Both steps use the same GitHub commit. The website and private staging directories need to be on the same filesystem for the installer to replace itself atomically.

GitHub is the source for the entire cPanel `loader.php`. Edit the installer at the root of this repository. Edit the booking modules in `src/`, then run `python3 tools/build_loader.py` to regenerate that section of `loader.php`. After any loader or website edit, run `python3 tools/release_manifest.py` and commit the generated manifest with the changes. The installer downloads the complete checked `loader.php` from that commit and verifies it against the manifest before replacing its local copy.

Edit the website in `dist/`. To change the shared menus, edit `templates/site-header.html` and `templates/site-footer.html`, then run `python3 tools/render_header.py`. After the `cpanel-website` GitHub check passes on `main`, sign in to the installer, check GitHub and review the new commit. Each update installs the six static pages and their verified, commit-specific assets. A folder containing unrelated pages is preserved.

## Community stories

For an existing installation, replace the uploaded `movies/loader.php` with the [latest checked loader](https://github.com/efrgdgr0024345/movies/releases/latest/download/loader.php) to enable story sharing. Sign in with the existing PIN and install the checked website commit.

Guests use **Share your story** under Our idea. Their story and optional display name are stored privately on the hosting server. Hosts publish, return, or discard submissions under **Review community stories** in the installer. Published stories appear under Our idea.

The later LLM moderation follow-up is [GitHub issue #1](https://github.com/efrgdgr0024345/movies/issues/1). The repository instructions carry the reminder forward whenever we work on stories again.

## Phone sign-in and tickets

1. Upload the [latest checked loader](https://github.com/efrgdgr0024345/movies/releases/latest/download/loader.php), sign in with the existing PIN and install the checked website commit. The booking tools use PHP `pdo_sqlite` and the same private storage as the installer.
2. Under **Ticket desk → SMS and payment settings**, enter the Twilio account details, Verify service SID for sign-in codes and Messaging service SID for entry passes. The server needs outbound HTTPS to `verify.twilio.com` and `api.twilio.com`.
3. In Stripe, add the HTTPS webhook URL shown in the Ticket desk. Subscribe to `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.expired` and `charge.refunded`. Save the live Stripe API key and the live webhook signing secret in the Ticket desk. The server needs outbound HTTPS to `api.stripe.com`.
4. Under **Screenings on sale**, enter the actual film, venue, Perth date and time, and seat capacity. Set adult, child and concession prices in AUD. The concession price must be lower than the adult price. Guests can still explore the demo while the schedule is prepared.

The guest signs in with a verification text. A confirmed payment creates one entry code for the group and sends it by SMS. The guest can also open it in **My entry passes**. Enter the code in **Ticket desk** and check the film, time and venue before admitting the requested number of guests. Guests can see the films they checked into in their portal.

Guests can opt into screening texts when they join and change that choice later. **SMS updates list** exports the current opted-in guests and their film preferences. Live sales and SMS require configured provider accounts. The demo runs without provider credentials and has sample prices and passes.

## Local checks

```sh
python3 tools/render_header.py --check
python3 tools/release_manifest.py --check
python3 tools/build_loader.py --check
php -l loader.php
python3 -B tests/loader_smoke.py
```

The smoke test covers installer setup and updates, page and asset integrity, community stories, phone sign-in, concession checkout, group admission and SMS opt-out in a temporary `/movies` folder. Local provider fixtures exercise checkout without sending texts or charging cards.
