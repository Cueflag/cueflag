# Contributing

Bug reports, fixes, and translations are welcome.

## Reporting a bug

Say what you did, what you expected, and what happened instead. These help most:

- The versions of WordPress, PHP, and Cueflag, and the browser.
- Where the video is: Mux, Bunny, YouTube, Vimeo, or a file.
- Your page cache and membership plugins, if any.
- Anything in the browser's console, or the PHP error log, that names Cueflag.

Never paste a key, a token, or a link to a private video. For a security problem, see [SECURITY.md](SECURITY.md) instead.

## Before a large change

Open an issue first. Cueflag stays small on purpose, and it is no fun to turn down finished work. [docs/design.md](docs/design.md) says what it is for, what it leaves to other plugins, and the rules that keep private videos private.

## Making a change

1. Build it and run the tests, as in the [README](README.md).
2. Add a test that fails without your change.
3. Run `composer test`, `npm test`, and `npm run typecheck`.
4. If you added or updated a library, run `npm run build` and `node bin/licenses.mjs`.
5. Say what changed, for someone who uses the plugin, under "Unreleased" in `CHANGELOG.md`, and update `cueflag/docs/manual.md` when it says otherwise.

A few habits of the code:

- Everything printed is escaped where it is printed. Input is checked against what it may be, not cleaned up.
- Text for people goes through WordPress's translation functions, and is in plain words.
- The player works from the keyboard and with a screen reader, on a phone, right to left, and with less motion when the device asks for it.
- Nothing on a page load waits for another company's server.
- A comment says why, not what. Some name a decision from the author's own notes ("P4-2", "design §13", "owner"). You don't need the notes: the reason is in the comment.

The browser tests aren't here yet. They depend on the author's own test site, and will follow once they run on a fresh WordPress.

By contributing you agree that your work is under Cueflag's license, GPL 2.0 or later.
