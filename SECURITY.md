# Security

## Reporting a problem

Please don't open a public issue. On this repository's **Security** tab, choose **Report a vulnerability**. Only the maintainers see it.

If you can't use GitHub for this, write to security@cueflag.com.

Say what someone could do, the steps, and the version. Don't include real keys, tokens, or members' data. Expect a first answer within a week.

Only the latest version gets fixes.

## What counts

Especially these:

- Watching a signed Mux video, or a video in a private Bunny library, or reading its transcript, without being allowed to see the page it is on.
- Reading a Mux or Bunny key from a page, a log, the REST API, or a copy of the database alone.
- Changing another person's progress or watch history, or completing their lesson.
- Making the server fetch an address it shouldn't, or running a script in someone else's browser.

These are known limits, not vulnerabilities:

- Someone who may watch a video can record it, or share a link that works until it ends (4 hours for a video and 6 for a live stream, unless the site changes it).
- Someone who can write files or run code on the site can read any key it uses.
- A viewer can pretend to have watched a video. Watch time isn't proof for a certificate.
