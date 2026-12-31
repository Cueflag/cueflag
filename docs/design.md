# How Cueflag is made

For people who want to change the code. [The manual](../cueflag/docs/manual.md) says how to use it.

## What it is for

One player for a WordPress site's long videos, in posts, pages, templates, and lessons. It renders a player, its transcript, and its search, remembers progress, and says who may watch. It isn't a membership plugin, a course plugin, or a video host: it asks them, through filters.

## From a block to a player

1. A block, a shortcode, or `cueflag_player()` calls `Render::player()` with the same arguments.
2. `Resolver` turns those into a `Media`: which service, which video, signed or not.
3. `Access` decides whether this viewer may see it. A refused viewer gets a sentence, not a hidden player.
4. `Render` prints the skin (`templates/skin.html`, filled by `Skin`), the media element, and one JSON block of settings.
5. In the browser, Video.js's elements run the player. `src/elements/cueflag-controller.ts` reads the JSON and adds what is Cueflag's: resume, chapters, captions, the mini player, renewing signed links.

The skin starts as Video.js's own, imported by `bin/import-skin.mjs` and then edited by hand. [skin-edits.md](skin-edits.md) lists every edit, so it can be done again after an update.

## Rules that keep private videos private

- **Fail closed.** A video known to be private is never given a plain address. With no usable key, it says it is unavailable.
- **Signed links are made on the server**, for one video and a few hours, and only after `Access` agrees. The browser asks again before they end, and `Access` is asked again.
- **The post's author counts.** A signed video plays only in a post whose author has the role set in Settings. Otherwise anyone who can write a draft could play any video whose ID they know.
- **References, not IDs.** The browser asks for a transcript, search, or progress with a sealed reference (`Ref`) that the server made. It names the video, the post, and who it was made for, so it can't be edited to name another.
- **Pages with a private video are never page-cached**, nor is a page whose video might be private but hasn't been looked up yet.
- **Everything another plugin's callback returns is checked.** Access needs a literal `true`. A callback that throws counts as "no", and is logged by its class only.

## Keys

In order: a filter (`cueflag_mux_credentials`, `cueflag_signer`, `cueflag_bunny_credentials`, `cueflag_bunny_signer`), then constants in `wp-config.php`, then a key saved in Settings. A constant that is there wins even when it is unusable, so a mistake shows instead of being covered up.

`Keys` encrypts a saved key with XChaCha20-Poly1305, under a key derived from the site's `AUTH_KEY` and `AUTH_SALT`, with the service and the site bound in. If those change, the saved key is "locked": Settings asks for it again, and private videos stay private. `KeyForms` tries a key before saving it, and never lets one that fails replace one that works.

## Other companies' servers

- Nothing on a page view waits for one. Titles, lengths, and policies are looked up in the background and cached. Until then the page does without.
- `Fetch` gets caption and transcript files. It takes only public `https` addresses, checks them against the addresses DNS gives, follows no redirects, and stops at a size and a time limit.
- What a service says is never shown or logged. Cueflag has its own sentence for each kind of failure.

## Progress

The browser keeps the position and the watched ranges, for everyone. For signed-in members they also go to one table, one row for each member and video. The server credits only as much new watching as the time that has passed allows. `Progress\History` says whether a person's history is kept at all.

## Integrations

Each is one class in `includes/Integrations`, and does nothing when its plugin isn't there: FluentCommunity (lessons that wait for their video), FluentCRM (a member's videos), Advanced Custom Fields. Presto Player has a converter in the block editor and nothing else.

## Tests

`tests/php` runs without WordPress: [Brain Monkey](https://github.com/Brain-WP/BrainMonkey) stands in for its functions. `tests/js` covers `src` and the block editor's helpers. `tests/fixtures/editor-parity.json` and `progress-parity.json` are read by both, for rules that exist in PHP and in JavaScript.
