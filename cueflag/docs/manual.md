# Cueflag manual

Cueflag plays a Mux playback ID, a Bunny Stream, YouTube, or Vimeo video, or a video file's address in a Video.js 10 player. Each player can have chapters, a Search button that finds words in the video, and a transcript under it that follows the video. Search and the transcript use a transcript file when one is set, and the video's own captions when not.

## Contents

- [Usage](#usage)
- [Signed playback](#signed-playback)
- [Mux API and the picker](#mux-api-and-the-picker)
- [Captions from the block editor](#captions-from-the-block-editor)
- [Uploading video from the block editor](#uploading-video-from-the-block-editor)
- [Live streams](#live-streams)
- [Autoplay and Loop](#autoplay-and-loop)
- [Languages](#languages)
- [Progress and resume](#progress-and-resume)
- [Sticky mini player](#sticky-mini-player)
- [FluentCommunity lessons](#fluentcommunity-lessons)
- [Compatibility](#compatibility)
- [Settings](#settings)
- [Analytics and consent](#analytics-and-consent)
- [Developer API](#developer-api)
- [Troubleshooting](#troubleshooting)
- [Credits](#credits)

## Usage
Block: add a "Cueflag Player" block and paste a Mux playback ID, a stream.mux.com URL, or a link to a video that isn't on Mux (see "Other video sources").

Shortcode, with chapters:

    [cueflag playback_id="…"]
    [cueflag_chapter time="0:00" title="Introduction"]
    [cueflag_chapter time="3:41" title="What to Back Up"]
    [/cueflag]

Always close it: with [/cueflag], or as [cueflag playback_id="…" /] when there are no chapters. A player holds only [cueflag_chapter] tags. WordPress pairs [cueflag] with the next [/cueflag] on the page, even one inside another shortcode such as a membership gate, so in post content and widgets Cueflag closes a player right after its chapters whenever anything else comes before its [/cueflag]: another shortcode, a gate, or the rest of the page after an unclosed player. That content then shows after the player, and gates pair with their own closers. An unclosed [cueflag] followed by another player before the next [/cueflag] is read as a single line, a player on its own: it takes no chapters, and any chapters between the two players belong to neither (visitors see nothing; editors see a note). Where a theme or plugin runs the shortcode itself, there is no such pass: another shortcode inside a player isn't shown, and editors see a note.

WordPress's own pairing leaks with a gate nested inside a gate of the same name, or with gates mis-nested inside each other, with or without Cueflag. Check gated pages logged out.

To link to a player, give it an id: [cueflag id="intro" …], or the block's "Player id". Ids are lowercased: link to #intro. Without one the id is made up (`cueflag-` and the first 8 characters of the playback ID, then -2, -3…) and can change when players on the page are added or moved.

### Shortcode attributes
[cueflag] takes these. Leave one out, or leave it empty, for the site setting.

* playback_id: a Mux playback ID, a stream.mux.com URL, or a link to a video that isn't on Mux (see "Other video sources"). Or src: any of those links.
* poster, title, title_display, id: as in the Developer API below.
* captions: two things. on/off, yes/no, true/false, or 1/0 (any case) turns captions on or off at the start. Anything else names a captions file: an https link to a .vtt (or cue points .json) file, or a media library ID. So media ID 1 can't be named here: give that file by its URL.
* captions_default: captions on or off at the start, on its own. It wins over captions, so captions="https://…/talk.vtt" captions_default="on" gives a file and captions on at the start. A value that isn't one of the words above is ignored.
* transcript: an https link to a cue points .json or a .vtt file, a media library ID, or "captions" (or "mux") for the video's own captions.
* search: on or off, the Search button.
* transcript_below: on or off, the transcript under the player.
* transcript_load: open, visible, or eager (see "Transcripts" below).
* transcript_collapsed: no starts an eager transcript open.
* back_to_start, pause_others: on or off.
* resume, sticky: on or off (see "Progress and resume" and "Sticky mini player").
* signed: marks the video as signed playback (see "Signed playback"). A bare word works: [cueflag playback_id="…" signed /]. It can only turn signing on. Any word that isn't clearly off counts as on.
* mode: live for a live stream (see "Live streams"). Anything else is on demand.
* autoplay: on starts the video by itself, muted; loop: on starts it again when it ends (see "Autoplay and Loop"). Off unless on is written: there is no site setting.
* mux_data, mux_data_cookies: off turns them off for this player. on is ignored: a player can't turn these on when the site has them off.
* playback_id_field, title_field, poster_field, transcript_field, chapters_field, captions_field, signed_field, autoplay_field, loop_field: a custom field to read the value from (see "Custom fields and page templates").
* mux_data_consent: on makes this player's Mux Data wait for consent (see "Analytics and consent"). off is ignored: a player can ask to wait, never to stop waiting.

### Block attributes
The block keeps every value as text, and empty means the site setting: the choice says what that is, for example "Site default (On)". Its side panel has these sections:

* Video: the playback ID or video link, "Choose video file" (from the media library), "Browse Mux library" when the Mux API is set up and you may browse it (see "Mux API and the picker"), the title and the poster.
* Transcript and chapters: the transcript file, the chapters, and how both show.
* Captions: the video's caption tracks on Mux (see "Captions from the block editor"), "Captions on at start", and the captions file.
* Lesson completion: only in FluentCommunity's lesson editor (see "FluentCommunity lessons").
* Playback: autoplay, loop, back to start, pause other players, resume, and the sticky mini player.
* Custom fields: see "Custom fields and page templates". It comes first, and open, in a Kadence element and in a block that already reads fields.
* Advanced (WordPress's own section, which also holds the CSS class): the player id, the stream type, "Signed playback", and Mux Data.

A setting that can't change anything is hidden: the transcript, chapters, search, captions file for search, loop, back to start and resume of a live player, the completion measure and threshold of a video that doesn't count, the threshold unless seconds are the measure, "Mux Data cookies" when the site doesn't allow them, "Mux Data waits for consent" when the site already waits, and "Signed playback" and Mux Data for a video that isn't on Mux. A value saved in the block is never cleared by that, and its setting stays in view.

In "Transcript and chapters":

* transcript ("Transcript"): as the shortcode's transcript. "Choose transcript file" picks a file from the media library and stores its ID. When you pick a cue points .json and the Chapters box is empty, the box is filled with the file's chapters, one "0:00 Title" line each, as the player would show them (a "<" in a title is written &lt;, so WordPress keeps it when the post is saved). They are then the block's own chapters: edit or remove them there, and a later change to the file no longer reaches the player. Chapters you have already written are never replaced, and nothing is filled in for a .vtt, a typed link or ID, or a file you can't open.
* transcriptBelow ("Show the transcript below the player"): on or off.
* transcriptLoad ("Load the transcript"): open, visible, or eager.
* search ("Search button"): on or off.

In "Captions", captionsFile is a captions file as a link or a media ID. For a Mux video it is for search and the transcript ("Captions file for search (optional)"), only needed when the video's own captions can't be found. For a video that isn't on Mux ("Captions file") it is also what the player's captions show.

In "Playback", resume ("Resume where the viewer left off") and sticky ("Sticky mini player") are the site default, on, or off. autoplay ("Autoplay (muted)") and loop ("Loop") are off until switched on: see "Autoplay and Loop".

In "Advanced", signed is a toggle ("Signed playback": see that section) and mode is the "Stream type", On demand or Live (see "Live streams"). "Mux Data waits for consent" is the site default or Wait for consent.

In "Lesson completion", completion ("Counts toward lesson completion") is empty (the site setting), on, or off. "Completion measure" and "Completion threshold (%)" go with it. They matter only in FluentCommunity lessons.

On the block, captions ("Captions on at start", in the Captions panel) is only the on-at-start flag, and captionsFile is the file. The shortcode's captions does both, as above.

### Turning another block into a Cueflag player
In the block editor, select the block, open its Transform menu (the icon at the left of its toolbar) and choose Cueflag Player. It is offered for:

* A Presto playlist: choose Cueflag Playlist (see "Playlists"). Every video in it must be one Cueflag can play.
* Presto Player's self-hosted, Bunny, YouTube, and Vimeo blocks, and a media hub video placed in a post: the video, poster, chapters, and first captions file are kept. What a Presto preset adds (its look, an email gate, or a call to action) isn't, and an autoplay with sound isn't either: Cueflag's is always muted.
* WordPress's Video block: the video, poster, captions, Loop, and autoplay when it was muted. Its caption becomes a paragraph under the player.
* WordPress's YouTube and Vimeo embeds. The caption becomes a paragraph under the player.
* A Shortcode block that holds one [cueflag …] and nothing else, or one [presto_player src="…"] with its chapters.

Pasting a link to a Mux, Bunny, or other .m3u8 stream on a line of its own makes a player too.

Nothing is converted by itself, or in bulk, and Undo brings the old block back. The choice isn't offered when the player would show something else: a clip of a longer Mux video (asset_start_time), a YouTube or Vimeo link that starts partway in or names a playlist, a Presto video with text overlays or private to members, a YouTube or Vimeo video to which Presto adds captions of its own or a muted preview, a video with several caption languages or an .srt file from this site, a shortcode with other text around it, or a setting a block doesn't have. A converted player starts with no saved progress from Presto.

### Custom fields and page templates
One player in a page template can show each post's own video. Set it up once, for example in a Kadence element, and fill in custom fields on each post.

In the block, open "Custom fields" in the side panel and choose a field for each value: Video, Title, Poster, Transcript, Chapters, Captions file for search, Signed playback. In the shortcode, name the field in an attribute that ends in _field:

    [cueflag playback_id_field="playback_id" transcript_field="transcript_json" title_field="post:title" poster_field="post:featured_image" /]
    [cueflag_transcript src_field="transcript_json" /]

* Sources: Advanced Custom Fields, plain custom fields, and the post itself. Title can be the post's title (post:title), author (post:author) or date (post:date); Poster can be its featured image (post:featured_image). The title shows on the player when Title display is Custom.
* The block's list has ACF's fields and custom fields registered for the REST API. For any other, choose "Another field, by name…", and type its name (not its label, and not its field_… key).
* The block's own values are the defaults, used when a field is empty. A default video ("coming soon", say) plays without the post's transcript, chapters, captions, or signed fields, which belong to the post's own video. With no video from either, visitors see nothing, and someone who can edit the post sees a note.
* Video takes a playback ID, a stream.mux.com URL, a link to a video that isn't on Mux, or a File field holding a video. Transcript and Captions take a File field, a media library ID, or a URL; Poster an Image field, an ID, or an http(s) or / URL.
* Chapters: leave the field out and they come from the cue points .json in the transcript field, as on any player. To type them instead, use a text area with one per line (0:00 Introduction), or an ACF repeater with the columns time and title.
* Signed playback: a field can turn signing on, never off. With the Mux API set up, each video is signed or not as Mux has it, so a public default and signed posts' videos (or the reverse) work in one player.

* Autoplay and Loop: the player's own switches are for its default video only, and never carry over to a post's video. A post's video starts by itself, or loops, only when that post's own field says so (a true/false field, or on, yes, or 1).

The post is the one the player is shown on. In a query block or a loop item it is each item's own post. In WordPress's Query Loop use the block, not the shortcode: WordPress runs shortcodes there after the loop, so a [cueflag] in one gets the page. A FluentCommunity lesson isn't a post, so fields don't work there.

Video fields made for you (needs Advanced Custom Fields): in Settings → Cueflag → Mux and uploads, "Cueflag video box", tick the post types whose posts should have their own video. Each of their posts then has a "Cueflag video" box under the block editor (open "Meta Boxes" at the bottom if it's closed):

* Video: "Upload a video to Mux", "Browse Mux library", or a typed ID or video link, with the same permissions as in the block. A signed video is remembered as signed.
* Cue points or transcript file: a .json or .vtt from the media library. Chapters come from a cue points file.
* Title, Poster, and Chapters, all optional. A blank Title is the post's title, and a blank Poster its featured image.
* Autoplay and Loop: for this post's video, both off unless ticked.

Ticking a post type changes nothing for visitors: a player shows these fields only once it reads them. In the block, "Use the post's Cueflag fields" (under "Custom fields", and in an empty player in a Kadence element) chooses them all at once; if the player reads some of them already, it adds only the missing ones and leaves your own choices. In the shortcode name them: cueflag_video, cueflag_cues, cueflag_title, cueflag_poster, cueflag_chapters, cueflag_autoplay, and cueflag_loop. Unticking a type hides the box and keeps the values.

"Cueflag video" is also a field type, for a field group of your own. It keeps the playback ID, followed by the word signed for a signed video ("abc123 signed"), or the link of a video that isn't on Mux; get_field() gives the ID or the link alone. Outside the block editor it is a plain text box for an ID or link. A player reads it from the post itself, not from inside a repeater or group.

A Kadence template, step by step:

1. In Kadence > Elements add a Content Section, and set Placement to Replace Single Content.
2. Under Display Settings, show it on the post type (or posts) it is for.
3. Add a Cueflag Player block. Paste the default video, if you want one, set Title display to Custom, and click "Use the post's Cueflag fields", or choose your own fields under "Custom fields".
4. To show the player to members only, wrap the player in the element with your membership plugin's blocks or shortcodes, or limit the element to them. Don't put a block that shows comments above a membership shortcode in the same element or post: WordPress lets an unfinished shortcode in a comment swallow the membership shortcode's opening tag, whatever it protects. Restricting the post's content alone doesn't cover an element: it is shown in place of the content, not inside it.

What is never read: a field whose name starts with "_", an ACF field named by its key, an ACF Password field, an ACF field with "Allow Access to Value in Editor UI" turned off, and anything on a post the viewer can't see. In a post's own content, a player reads another post's fields only when the content's author can edit that post, and so can the author of any synced pattern, Kadence query, or query card the player is in. Kadence elements, block widgets, and block theme templates can read any post they show, since only people who manage the site write those. A pattern, query, or card whose author's account is gone reads no other post's fields. Content a plugin brings in its own way (a FluentCommunity lock screen, or another plugin's shortcode or block that shows a video kept in its own post) and WordPress's block preview route read no fields. A shortcode that names fields works only where it is written in the content itself: one that a block shows from a visitor's comment, a member's name, or a post's title reads nothing. In a synced pattern, a shortcode with fields needs WordPress 6.8 or later; the block has no such limit. Turn that ACF setting off for anything secret, such as a stream key: whatever a title reads is printed on the page.

To link to a moment, end the page's address with #t=12:30 for its first player, or #intro&t=12:30 for the player with that id. A time is 12:30, 1:02:30, 750, or 12m30s. The page scrolls to the player, which waits there (instead of where the viewer left off) until the viewer plays it. An ordinary link like that on the same page seeks and plays, as a timestamp does, and #t=… there means the nearest player. A live player, or a time past the end, is ignored. In a FluentCommunity portal the address belongs to the portal, so use it on ordinary pages. ?cueflag_t=750 (seconds) in the address does the same for the first player: Cueflag gives search engines that form, which don't keep what comes after a #.

### Playlists
One player with a list of videos: beside it on a wide page, under it on a narrow one. The list has each video's title and length, and marks what the viewer has watched. Choosing a video plays it, and when a video ends the next one plays.

Block: add "Cueflag Playlist" and add Cueflag Player blocks in it. Each keeps its own settings; its title is its name in the list ("Video 1", "Video 2" when it has none). The playlist's own side panel has its title and "Play the next video when one ends". To make a playlist of players you already have, select them together, and choose Cueflag Playlist from the Transform menu; choose Cueflag Player there to take one apart.

Shortcode:

    [cueflag_playlist title="My course"]
    [cueflag playback_id="…" title="Lesson one" /]
    [cueflag playback_id="…" title="Lesson two" /]
    [/cueflag_playlist]

next="off" stops the next video from playing by itself.

Only the first video is loaded with the page; the others load when they are chosen. Each checks access for itself: a video the viewer may not watch keeps its place in the list, without its title. Videos inside a membership shortcode in the playlist are left out when that shortcode hides them, and whatever it says instead shows after the playlist. Loop does nothing in a playlist, and only the first video can start by itself. A YouTube or Vimeo video that follows another kind waits for the viewer to press play. In a FluentCommunity lesson, a playlist completes the lesson at its last video that counts. A link to #id, or to a moment (#id&t=1:20), opens that video in its playlist. A playlist with one video is just a player.

### Timestamps
[cueflag_time time="0:31"]Blaine: Hello…[/cueflag_time] puts a "0:31" button in front of the text; clicking either plays the video from there without scrolling the page. For the time alone write [cueflag_time time="0:31" /], with the "/]": without it WordPress pairs the tag with the next [/cueflag_time] on the page. stamp="hide" keeps the time hidden until it gets keyboard focus, stamp="show" always shows it, and leaving it out follows Settings → Cueflag. With no text the time always shows. for="intro" plays the player with that id; without it, the nearest player (see "Pairing", under Transcripts). A timestamp holds text and markup only: in post content, one that holds another shortcode (a gate, say) before its [/cueflag_time] becomes the time alone, with its text after it; elsewhere it shows only its time, and editors see a note. Bracketed text that isn't a shortcode, such as [laughs], stays part of the text.

That pairing pass runs on post content and widget text only. Where a theme or plugin runs do_shortcode() itself, a timestamp still shows only its time when it took in another shortcode, but text after a stray closer isn't protected there: the same limitation as players.

To give another shortcode name the same handling (a [pptime] shim, say), register it straight to Cueflag and name it in the cueflag_timestamp_tags filter: add_shortcode( 'pptime', array( \Cueflag\Shortcodes::class, 'time' ) ) and add_filter( 'cueflag_timestamp_tags', fn( $tags ) => array_merge( $tags, array( 'pptime' ) ) ). Don't wrap Render::time() in your own callback: that skips both protections.

### Transcripts
Every player offers a transcript under it, unless Settings → Cueflag or the player turns it off. It starts collapsed, except when it loads visible, or eager with transcript_collapsed="no". It shows the player's transcript file. With no file, it shows the video's own captions, grouped into paragraphs. It is left out when the video has no captions and Cueflag already knows it. If the first open finds none, the transcript says so and hides its toggle. Clicking a time in it plays from there. The "Auto-scroll" box keeps the current paragraph in view; it is on by default, and each browser remembers it.

It is a bar right under the video, as wide as it, with a border in the accent color; click it to open or close the transcript. Drag the corner at the bottom of the open box to make it taller or shorter, up to the whole transcript, or focus that strip and press the arrow keys, Home, or End. The box keeps that height until the page is left. Two checkboxes at the end of the bar: Auto-scroll follows the video, and Highlight words marks the words being spoken; both start on, and the browser remembers each. A [cueflag_transcript] placed elsewhere looks the same, with space around it.

A transcript somewhere else on the page: [cueflag_transcript src="…" /]. It is always self-closing: in post content Cueflag drops any [/cueflag_transcript]. It takes:

* src: an https link to a .json or .vtt file, a media library ID, or "captions" (or "mux") with playback_id="…".
* playback_id: the video, for src="captions".
* captions: a captions file, tried before the video's own captions when src="captions".
* for: the id of the player to play when a time is clicked. Without it, the nearest player.
* load: open (loads when first opened; starts collapsed), visible (loads when scrolled into view; starts open) or eager (in the page, for search engines and find-in-page; starts collapsed). Empty: the site setting. An eager src="captions" (eager given here, or by Load transcripts set to With the page) fetches the captions while the page renders when they aren't cached yet: that first view can wait for Mux, up to about 30 seconds.
* collapsed: no starts an eager transcript open.
* heading: h2, h3, or h4, for the chapter titles in it. Anything else is h3.
* id: the element's id. Without one: the player's id and `-transcript` with for=, else `cueflag-transcript`, then -2, -3…
* signed: the transcript of a signed video (signed, or signed="yes"). It gets the same cueflag_can_view answer as the video: a callback that refuses the video refuses its transcript too. A transcript with playback_id is signed when its video is; a lone one needs the attribute. See "Signed playback".

A .json file is the cue points format: paragraphs, each with its text and timed segments, and optional chapters. When a player has no chapters of its own, it uses the chapters of its .json transcript.

A .vtt file, or the video's captions, becomes paragraphs. A new one starts when the speaker changes (`<v Name>`, or a line starting with ">>" or "- "), after a pause of 2 seconds or more, at the end of a sentence once it holds 400 characters, and always at 1,200 characters.

A transcript loaded eager whose file can't be read shows nothing. With WP_DEBUG on, editors get an HTML comment naming the source and why.

Pairing: a transcript or timestamp without for= plays the nearest player. Walking out from it, the first enclosing element that holds a player gives the closest player before it, else the first player after it. Failing that, the only player on the page.

### Search
The Search button shows on the player, from before the first play. Type two or more characters: the matches show as marks on the progress bar (at most 500), and choosing one plays the video from there. Previous and next go from the current match, else from the playhead, and wrap around. Search ignores case, accents, and the kind of quote mark, and a phrase can run across caption lines.

It searches the transcript file when that is a .json or .vtt file. Otherwise it searches the captions: a captions file first, then the video's own captions. Mux captions are found through the video's public HLS manifest, in the language closest to the site's. No Mux API key is needed.

### Other video sources
Anywhere a Mux playback ID goes (the block, the shortcode, PHP, a custom field, a "Cueflag video" box), Cueflag also takes an https link to:

* A video file: .mp4, .m4v, .mov, or .webm, on any host, your own media library included. The block's "Choose video file" button fills in a media library video's address; a custom field may hold a video attachment. What plays depends on the viewer's browser: an .mp4 with H.264 video and AAC audio plays in all of them.
* An HLS stream: .m3u8. Its host must allow other sites to read it (CORS headers), for the playlist and the video both.
* A Bunny Stream video: its HLS playlist URL, or another of the addresses Bunny gives it under https://vz-….b-cdn.net/<video ID>/ (any other file on a b-cdn.net address is an ordinary video file). Bunny's embed and play links (iframe.mediadelivery.net, player.mediadelivery.net) work once the library's pull zone is in Settings → Cueflag → Other sources, because the link doesn't name it. One zone, for the whole site; videos in another library need their playlist URL.

Chapters, search, the transcript, resume, the mini player, autoplay, loop, and FluentCommunity's lesson completion work as they do for Mux videos. What is different:

* Captions: for a file or an .m3u8 stream, set a captions file. It feeds search and the transcript (with no captions file and no transcript there is no Search button), and is added to the captions menu when the video first plays (called "Captions"). A stream's own captions show as well. For a Bunny video Cueflag uses the captions Bunny has, in the site's language, else English, uploaded or transcribed; a captions file set on the player is used instead. Only one language is offered. Cueflag keeps a copy for a day, so a correction made at Bunny can take that long to show.
* Poster: a file or stream has none until you set one; the first player on a page shows its first frame. A Bunny video uses its thumbnail.jpg. If you chose another thumbnail at Bunny, that file may be missing: set the poster.
* A file, a stream, and a video in a public Bunny library have no private link: anyone who can see the page can copy the address and share it, and "Signed playback" does nothing for them. A file host or library that allows only some domains must allow yours. Keep a video that must stay private on Mux, signed, or in a private Bunny library (see "Bunny Stream: private videos, library, and uploads").
* Mux Data isn't sent, and there is no Mux title: a title display of "Mux title" shows the player's own title, else the title in your Bunny library.
* A lesson in seconds mode takes the video's length from the viewer's browser, as for a Mux video without the Mux API. For a video in your own Bunny library, with the API key set up, it comes from Bunny.
* Progress and "watched" records belong to the video's address, without what follows a ? or #. A changed token or version keeps them; moving or renaming the file starts them again. For Bunny they belong to the pull zone and video ID, whichever link you use.
* A link with user:password@ in it, an http link, or an address with a space, quote, or square bracket isn't accepted (write a space as %20).

For YouTube and Vimeo, see the next section.

### YouTube and Vimeo
A YouTube or Vimeo link works anywhere a Mux playback ID goes: a watch, share (youtu.be), Shorts, or embed link; or a vimeo.com or player.vimeo.com link, an unlisted video's with its code. Not a playlist, a channel, or an event, and a start time in the link (t=) is ignored: use a link to a moment, or a chapter.

The video plays in the service's own frame, by its rules:

* YouTube videos keep YouTube's own player and controls. YouTube allows nothing on top of it, so Cueflag's control bar, search, mini player, and "back to start" aren't used. The chapters are a list under the player, with the transcript.
* Vimeo videos get Cueflag's controls when their owner is on a paid Vimeo plan, which is what lets Vimeo's be hidden. Otherwise, and until Cueflag has asked Vimeo which it is, they keep Vimeo's own and work like a YouTube one.
* Works for both: chapters, a transcript that follows along, [cueflag_time] stamps, links to a moment, "resume where you left off", Loop, pausing the other players, the Progress list, and speeds up to 2x. Never: autoplay, live streams, Mux Data, signed playback.
* Captions are the ones at YouTube or Vimeo. A captions file set on a Vimeo player is only for search and the transcript.
* A YouTube video never counts toward completing a FluentCommunity lesson: YouTube's rules don't allow watching one to be a condition. They also don't allow charging for access to one; check them before putting a YouTube video behind a membership. Vimeo videos count.
* Neither can be private here: "Signed playback" does nothing. Vimeo's own setting for which sites may show a video applies, and must allow yours.

What a visitor's browser asks of them: before the video is played, only its thumbnail, from i.ytimg.com or i.vimeocdn.com. Untick "Show the service’s thumbnail when a player has no poster" in Settings → Cueflag → Other sources and nothing is asked until then; a poster you set is used either way. Once played, the service's player loads in full, and its own terms and cookies apply: YouTube from youtube-nocookie.com (with a script from www.youtube.com), Vimeo with its "do not track" setting. Your server asks YouTube or Vimeo for a video's title, thumbnail, and length (and, for Vimeo, its owner's plan) in the background, asks again after a day, and never keeps an answer longer than 28 days.

### Where to keep keys
Mux and Bunny keys can go in one of two places. If a key is in both, wp-config.php is used, even when what is there is wrong.

* wp-config.php (recommended). The lines to add are on the settings page, and in the sections about each service.
* The settings page: Settings → Cueflag → Mux and uploads, or Other sources. "Save it on this page instead" says where to find the key and takes it. Where it can, Cueflag tries the key first, and never puts one the service refuses in the place of one that works. (Bunny's token key is tried with the Check button, and a signing key only once the Mux API is set up and you have a signed video.) Only an administrator can save or remove one. A saved key is never shown again, only the last four characters of its ID (of the key itself, for Bunny).

A key saved on the settings page is encrypted in the database (XChaCha20-Poly1305), with AUTH_KEY and AUTH_SALT from this site's wp-config.php. So a stolen copy of the database, or a backup of it, doesn't give the key away. It is no protection against someone who can also read the site's files, or run code on the site: they can read a key in either place. If either place may have been seen by someone else, delete the key at Mux or Bunny and make a new one.

* If AUTH_KEY or AUTH_SALT changes (some security plugins change them), or the database is copied to a site with others, the saved keys can't be read any more. So keep your own copy of each: Mux shows a secret only once. Until you save them again, videos that need them say they are unavailable, or don't start; they never play unprotected instead. (The Mux API token is also how Cueflag finds out that a video is signed when its block isn't marked so. Without it such a video doesn't start, and transcripts that a cueflag_can_view callback guards only for signed videos aren't guarded. Tick "Signed playback" on those blocks and neither depends on the token.) The settings page says so, and the PHP error log does, once an hour.
* If wp-config.php has no security keys of its own, nothing can be saved on the page: WordPress would keep them in the database, beside what they protect.
* On multisite, a saved key belongs to one site.
* Remove deletes the saved key from this site. It stays valid at Mux or Bunny until you delete it there. Deleting the plugin removes saved keys too, on every site of a network.

### Bunny Stream: private videos, library, and uploads
Bunny support is experimental: it is built from Bunny's documentation and hasn't been used with many real libraries yet. Please report what doesn't work.

No key is needed to play a public Bunny video. Two optional keys add more, for one library per site. Put its pull zone and library ID in Settings → Cueflag → Other sources, and the keys in wp-config.php, above "That's all, stop editing!" (or save them on that tab: see "Where to keep keys"):

`define( 'CUEFLAG_BUNNY_TOKEN_KEY', '…' ); // private playback
define( 'CUEFLAG_BUNNY_API_KEY', '…' );   // the library list, and uploads`

At Bunny, both are in the Stream library: the API key under API, the token key under Security (or the pull zone's Token Authentication). Cueflag never shows, logs, or sends a key to a browser. An error log line names only the constant that is wrong.

Private playback:

* Turn on token authentication at Bunny for the library's CDN, then add the token key here. From then on every video of that pull zone plays with a link that ends after 4 hours (cueflag_token_ttl) and is renewed while the video plays, for every viewer who may see the page, in posts whose author has the "Minimum role for signed videos" (Editor, unless you change it: see "Signed playback"). A copied link stops working when it ends. Nothing changes in your posts.
* For a private library, turn off Keep Original Files, MP4 Fallback, and Early-Play at Bunny. One link opens everything Bunny keeps for that one video, those files included, so a viewer could download them while a link lasts. MediaCage DRM must be off too: with it, videos play only in Bunny's own player.
* Do both steps together: with the key here and token authentication off, videos may not play; with it on and no key, they don't.
* Then press Check on the settings tab. It asks Bunny for one video with and without a link, and says whether the library is private and plays.
* A video in another pull zone still plays only if it is public.
* An ordinary page cache is safe: a page with a private video is never cached, as for Mux's signed videos. If Cueflag learns the zone is private after a page was cached, purge the page cache.

With the API key and library ID:

* "Browse" in the block and in a "Cueflag video" box lists the library, newest first, with a search that Bunny does. With Mux set up too, the window has a tab for each. Choosing a video fills in its address.
* The block shows the video's title, length, chapters, and captions, and says when Bunny is still encoding it or couldn't.
* Bunny's chapters are used when the player has none of its own and its transcript file has none. Titles, chapters, captions, and lengths are read in the background and kept for an hour, so the first view after a change may show the old ones.
* Uploads: "Upload a video" in a blank block, a FluentCommunity lesson, or a "Cueflag video" box can send the file to Bunny, straight from the browser. With Mux set up too, the dialog asks where to send it; "Send uploads to" in Settings chooses which it starts with. The largest file, and who may upload, are as for Mux. Whether a video is private depends on the library, not on the upload. Keep the page open until the file has gone; leaving asks first, and leaving anyway cancels it. A cancelled upload's empty video is deleted at Bunny, and an abandoned one's within two days; Cueflag never deletes a video that has a file.
* Generated captions are off each time: Bunny charges for them, about $0.10 for each minute of video in each language. Tick them for a video and Cueflag asks for them once, when the video is ready. They show on the site within about 10 minutes of Bunny finishing them; captions added at Bunny another way, within about an hour.
* A read-only API key lists the library but can't upload.

A site with a Content Security Policy needs https://vz-….b-cdn.net in connect-src, media-src, and img-src, and https://video.bunnycdn.com in connect-src for uploads.

### Captions files
A captions file (the shortcode's captions, the block's captionsFile, or [cueflag_transcript captions]) is any .vtt file, or a cue points .json. It is tried first; if it can't be read, Cueflag uses the video's own captions instead. A bad captions file is ignored silently: it gets no editor note.

### Uploads
* .vtt files upload to the media library as they are. So do .srt files, for people who can upload files. WordPress knows .srt as text/plain, but PHP reads a real SRT file as application/x-subrip, and WordPress refuses a file whose detected type differs from its extension's, even for an administrator. Cueflag steps in only when the name ends in .srt, PHP says application/x-subrip, the user may upload files, and the first 2 KB open like an SRT file (a cue number, then a timing line). A .txt or .php that looks like SRT is left to WordPress. WordPress doesn't take .json uploads: allow them with an upload_mimes filter or a plugin, or upload the file elsewhere and use an https link.
* "Choose transcript file" stores the attachment's ID. The post's author must be able to read the attachment: an author can't show the attachment of someone else's draft this way. Private and trashed attachments, and attachments whose parent is trashed, are refused. With no post (a template, say), the attachment must be public. These checks apply to a media ID only.
* A link to a file in this site's uploads folder is read from disk, not fetched, and none of the attachment checks apply: the file is read whenever the web server would serve it to everyone, even when it belongs to a private post. A file the web server wouldn't serve to everyone is refused: one under an .htaccess with an access rule, or in woocommerce_uploads, or edd (see cueflag_private_upload_dirs and cueflag_upload_is_private below).
* A link on this site's own host outside the uploads folder is refused, not fetched.
* Any other link must be https on another public host, and must answer 200 itself: Cueflag doesn't follow redirects, so share links that redirect (Dropbox, Google Drive), CDN or canonical redirects, and http links that redirect to https all fail. A link that fails is retried after 5 minutes, and editors see why only with WP_DEBUG on, and only when the page reads the file as it renders (an eager transcript, or a player's chapters from a .json).
* A fetched file is kept for 12 hours, so a changed file at the same link can take that long to show. A file that is too large or isn't a transcript is tried again after 12 hours. A file whose parsed form is over 2 MB (a long .vtt, say) isn't kept: it is fetched on every request, and requests that arrive while it is being fetched get "still preparing".
* Files can be up to 4 MB; a .json, up to 2 MB.

## Signed playback
A Mux playback ID with the "signed" policy never plays without a short-lived token, so a copied stream address or embed stops working when its token runs out. Cueflag makes the tokens on the server, for every viewer who may see the page the player is on, and refreshes them while the video plays. A public playback ID needs none of this, and plays as before.

Who may watch is the page's question, as for a public video: where WordPress lets a viewer see the post (it exists, isn't password-protected, and is published or readable by this logged-in viewer), a signed video plays for them, provided the post's author may use signed videos (see "Whose posts" below). To keep a signed video to members only, a membership or course plugin refuses everyone else through cueflag_can_view (see "Who may watch" below). FluentCommunity lessons do this for you.

Whose posts. Signed videos play only in posts whose author has the role in Settings → Cueflag → Mux and uploads → "Minimum role for signed videos", or a higher one: Administrator, Editor (the default), Author, or Contributor. It covers signed Mux videos and videos in your private Bunny library, with their transcripts, search, and saved progress. Without it, anyone who can write a post could play any signed video whose ID they know.

* The post's author counts: the person named as its author now. Not who is watching, and not who edited it last. So a post stops playing signed videos when its author is given a lower role, and starts when an Editor is made its author. A post with no author, or whose author's account is gone, plays none.
* Everyone is refused alike, administrators included. Visitors see "This video isn't available to you."; people who can edit the post also see why.
* Roles made by plugins count by what they can do: Administrator is manage_options, Editor edit_others_posts, Author publish_posts, and Contributor edit_posts.
* A player in a template that shows a post (a Kadence element, say) counts as in that post, even when an administrator made the template.
* Widgets, and templates on pages that aren't a single post, have no post author, and aren't affected. FluentCommunity lessons follow FluentCommunity's own rules.
* A synced pattern counts as its own author's as well as the post's: both need the role. Otherwise an Author could change which signed video a pattern shows in an Editor's post.
* So does any other post a player is written in, a Kadence query's card for example, and in a block theme's templates too. What a site's own template says is the site's.
* Text that isn't the post's own counts as nobody's, and never plays a signed video. WordPress runs the shortcodes in whatever a post's blocks print, such as a visitor's comment in a Latest Comments block. A media ID in such text is ignored too, unless anyone may read that file. In post content and widgets, square brackets printed by WordPress's blocks for comments, people's names, searches, tags, and categories, lists of posts or pages, another post's title, text, or fields, and RSS are plain text, because an unclosed one could otherwise undo a membership shortcode further down the page. So are those in the preview of a link to another site. (What a block binding shows of another post's fields is covered from WordPress 6.7.) So a membership shortcode kept in a custom field doesn't work, and what it holds is shown, where a Query Loop shows that field with a block binding: put the shortcode around the block instead. Kadence's custom fields work as before.
* A page builder or a plugin that keeps shortcodes of its own, and prints them inside the content, looks the same to Cueflag. Use the Cueflag Player block or a shortcode in the post itself, or, where only people you trust can write what it prints, answer true from cueflag_signed_source_allowed for that shortcode or block.
* A cueflag_can_view callback can refuse more, but can't allow what this refuses.

Setting it up:

1. In the Mux dashboard, create a signing key. Mux shows the private key once.
2. Add both values to wp-config.php, the key exactly as Mux gives it (base64; a raw PEM is accepted too), or save them in Settings → Cueflag → Mux and uploads (see "Where to keep keys"):

    define( 'CUEFLAG_MUX_SIGNING_KEY_ID', '…' );
    define( 'CUEFLAG_MUX_SIGNING_KEY', '…' );

   The key is never stored in the database, shown, logged, or sent to a browser. Settings → Cueflag → Mux and uploads has a "Signed playback" row that says "Ready. Signing key ID ending …xxxx" (the last four characters of the ID only), or what is missing. Code that keeps the key elsewhere (a secrets manager) can return a \Cueflag\Mux\Signer from the cueflag_signer filter; add that filter before init.
3. Make a signed playback ID in Mux (or use an asset's signed policy) and put it in the player as usual.
4. Mark the player signed: the block's "Signed playback" toggle (under Advanced), [cueflag playback_id="…" signed /] (signed="yes" works too), 'signed' => true in cueflag_player(), or "signed" => true from the cueflag_resolve_media filter. Marking only turns signing on: a later source (the filter, say) can never turn it off. Only Mux can: an ID it says is public is played without a token, since Mux refuses one there. Without the Mux API (see "Mux API and the picker"), Cueflag doesn't ask Mux whether an ID is signed: an unmarked signed ID simply doesn't play. With it, a signed ID is detected, so the mark is only needed until the first lookup has finished.
5. Optional: to keep the video to some viewers only, add a cueflag_can_view callback that refuses the rest (next section). Without one, the video plays, signed, for everyone who can see the page (in posts whose author has the minimum role).

Who may watch. Since 0.7.0 a signed video starts as a public one does: cueflag_can_view starts at true for it, and an integration may refuse. (It isn't asked when the post's author is below the minimum role: that is refused already. Until 0.7.0 it started at false, and a signed video played for nobody until a callback said yes.) Only a literal true allows, so a callback that returns false, null, or a WP_Error refuses. Write the callback for your own media only, and pass $allowed through for everything else, or you will refuse (or open) other plugins' videos too. It runs for five purposes: render (the player is printed), playback (tokens are made, at render and on every refresh), transcript and cues (a transcript's words, and search) and progress (a logged-in viewer's saved position and watched seconds are read or written; see "Progress and resume"). A callback that refuses a viewer should refuse every purpose: refuse playback only and the video's words still reach them through transcript and cues. A scope is the prefix of $resource->scope ("fc_lesson:12" has the prefix fc_lesson); answer only for a scope you own:

    add_filter( 'cueflag_can_view', function ( $allowed, $resource, $user_id, $purpose ) {
        if ( ! $resource->signed || '' !== $resource->scope ) {
            return $allowed;
        }
        return $allowed && $user_id > 0 && my_plugin_user_has_access( $user_id, $resource->media );
    }, 10, 4 );

$resource->signed is about the video, not the mark: with the Mux API set up, a public video in a player marked signed isn't signed, and this callback lets it through. To refuse a public video, test $resource->media or $resource->post_id instead.

The scope check matters: a scoped resource is another integration's to decide (FluentCommunity decides its lessons' videos, which still need its yes), and without it this callback would replace FluentCommunity's answer for a signed lesson video. FluentCommunity lessons decide for themselves: see "FluentCommunity lessons".

What signing doesn't do on its own. On a page anyone can see, anyone can watch: the tokens go to every viewer of the page. A membership plugin that hides a published post by filtering its content, while WordPress still counts the post as public, doesn't stop Cueflag making tokens for whoever is shown the player (the REST API's copy of the post, say, if that plugin doesn't hide it too) unless it, or a small callback, refuses through cueflag_can_view. A visitor's signed player holds a reference that expires 12 hours after the page loaded (on a post or not; an unsigned player's on an ungated post doesn't expire), so a saved copy of the page can fetch new tokens from the server for 12 hours, not for ever. cueflag_ref_ttl shortens that, and a callback that refuses visitors stops it. When the reference expires, the next refresh is refused: the video plays until its current token runs out, then shows "Session expired" with a Reload button, and search and the transcript say to reload. A visitor who came through a gated render (a membership plugin's ?key= link, say) has a 3-hour reference, as before 0.7.0: after 3 hours search and the transcript ask for a reload, and the video, whose refresh is then refused, plays to the end of its 4-hour token and shows the prompt. A reload carries on.

The signing key signs any signed playback ID in its Mux environment, not only the ones you meant to sell. Anyone whose posts may play signed videos can have Cueflag make tokens for any signed ID they know: by default editors and administrators, and also authors or contributors if you lower "Minimum role for signed videos" (a draft's author previewing it is enough). And the ID isn't secret from viewers: every token names it (its sub claim), so a member who watches a signed lesson can read that lesson's playback ID and paste it into a post of their own if their role is high enough. If you lower the role, keep paid video in its own Mux environment, with its own signing key, away from the IDs your authors use, or refuse it in a cueflag_can_view callback for everything but the posts or lessons it belongs to. WordPress's block renderer route (/wp-json/wp/v2/block-renderer/…, which lets anyone with edit_posts render a block with any attributes and no post) never gets tokens or a reference: every Cueflag player there renders as "This video isn't available to you." and every transcript as nothing, signed or not (a video the Mux API hasn't looked up yet renders unsigned at first, and its reference would be honoured as signed once the lookup says so). Cueflag's editor doesn't use that route.

Tokens. There is one for the video and its captions (audience v), one for the poster (t) and one for the storyboard previews (s). They last 4 hours for on-demand video and 6 hours for live, and are made again on every page view and every refresh, never cached. cueflag_token_ttl( $ttl, $resource, $user_id ) changes the lifetime; the answer is kept between 300 seconds and 86400 (24 hours). A longer life means fewer refreshes; a viewer whose access ends keeps playing until their current token expires. To cut a viewer off at once, delete the signing key in Mux.

Refreshing. Mux signs every playlist of a stream with the token's expiry, so a new token only helps once the video is loaded again from it. The player asks Cueflag for new tokens 10 minutes before expiry (a fifth of the lifetime, between 30 seconds and 10 minutes), and checks again when the tab comes back, the page is restored, or the player starts, fetching only if the token is stale by then. Cueflag then reloads the stream from the new token before the one in use expires: on a pause when there is one, at the moment a play starts, immediately for live, and otherwise 45 seconds before expiry, which is a brief stall while the video is playing. The position is kept. Each refresh runs the whole policy again, so a lapsed membership is refused there.

When it can't go on: if a refresh is refused or fails until the token runs out, the video plays to the end of the token, then pauses and shows "Session expired. Reload the page to keep watching." with a Reload button (or "This video isn't available to you any more." or "Log in again to keep watching."). It never falls back to an unsigned address. A refresh that fails for a network reason is retried.

Caching. A page with a signed player, or a signed [cueflag_transcript] on its own, is never page-cached by caching plugins (DONOTCACHEPAGE), whether the viewer is allowed or refused. Cueflag also asks for no-store headers, but on a normal page that is best effort: the headers have usually been sent by the time the content renders (logged-in viewers still get WordPress's own no-cache headers). A signed player in a REST response (a FluentCommunity lesson) gets no-cache headers for visitors too. The tokens are in the page and in the token route's answers, so where a CDN or server cache stores HTML (Cloudflare APO or a cache-everything rule, Varnish, an nginx fastcgi_cache, a host's cache), a bypass for the pages with signed players is required: don't rely on the headers. Pages cached before you mark a video signed will keep the old public player, and playing stops when you delete the public playback ID in Mux, which is the point.

Tokens in the page. Video.js reflects the signed stream, poster, and storyboard addresses into the player's attributes, so a token is visible in the page's DOM while the page is open. Signed players carry masking hooks for session-replay tools (the class rr-block, data-hj-suppress, data-clarity-mask); the site owner should also exclude them in the tool's own settings. A log of HTTP requests (a security or logging plugin, a proxy) can also see the token in a Mux address, and the 5-minute token Cueflag uses on the server to read the video's captions.

Transcripts and search. A signed player's transcript, search, and captions are as private as its video: they carry the same marker and get the same answer. Cueflag reads the captions of a signed video on the server with a 5-minute token it uses at once and forgets; only the parsed text is cached. A caption provider that can do the same implements \Cueflag\Captions\SignedProvider. A lone [cueflag_transcript signed] (no video beside it) needs the attribute: the filter can't sign a transcript that has no video.

Moving a video from public to signed: create a signed playback ID, put it in the player, mark the player signed, then delete the public ID in Mux. Pages cached with the old ID stop playing, and purge your page cache.

Rotating the key: create a new key in Mux and change both constants. New tokens use it at once. Tokens already issued work until they expire, unless you delete the old key in Mux, which stops them at once.

## Mux API and the picker
Optional. With it: an asset picker in the block editor, signed playback IDs found without ticking "Signed playback", each video's length from Mux (used by seconds-watched completion), and, with a Read and Write token, a Captions panel that adds and deletes a video's caption tracks (see "Captions from the block editor") and an upload button that sends a video file to Mux (see "Uploading video from the block editor"). Without it, everything else works as before.

Setting it up:

1. In Mux, open Settings → Access Tokens and make a token for the environment that holds your videos. Give it "Mux Video: Read" for the picker and for lookups, or "Mux Video: Read" and "Write" to add and delete captions and to upload video from WordPress. Don't give it Mux Data or System. A Read and Write token can change and delete videos, so look after it: wp-config.php is the best place (see "Where to keep keys"). It is not the signing key: the signing key makes playback tokens and can't call the API.
2. Add the token's two values to wp-config.php, or save them in Settings → Cueflag → Mux and uploads:

    define( 'CUEFLAG_MUX_TOKEN_ID', '…' );
    define( 'CUEFLAG_MUX_TOKEN_SECRET', '…' );

   The secret is never shown, logged, or sent to a browser; it is kept out of the object that holds it, so printing or serializing that object doesn't show it. Code that keeps the token elsewhere can return a \Cueflag\Mux\Credentials from the cueflag_mux_credentials filter. Settings → Cueflag → Mux and uploads has a "Mux API" row that says "Configured (token …xxxx)" (the last four characters of the token's ID only), or which constant is missing or unusable. It also says whether the token can write: "Read and Write: captions can be added and videos uploaded from the block editor", "Read only: replace the token with a Read and Write one to add captions or upload video from WordPress", or that Cueflag couldn't tell. "Check again" asks Mux again (the answer is kept for 12 hours otherwise). Mux has no call that reports a token's permissions, so Cueflag sends one harmless write that can't succeed, a request to add a track to an asset ID that can't exist, and reads the refusal. That request is sent from Settings and also when the Captions panel is opened and the answer isn't cached: a POST to a made-up asset that changes nothing. The answer is kept for 12 hours, or 5 minutes when it was unclear.

Cueflag sends GET requests to api.mux.com over HTTPS, with a 5 second timeout, no redirects, and a 1 MiB cap on the answer. The token goes nowhere else. It sends a POST, PUT, or DELETE only for the Captions panel's Add and Delete, for an upload's start and cancel, and for the write check above, and only when a person asks. After an upload starts, the editor's GET requests follow it (and its video) at Mux. When Mux answers 429, Cueflag waits (it follows Retry-After, from 20 seconds to an hour) before asking again.

What it asks and keeps. For each playback ID: its policy (public, signed, or drm), whether it is an asset or a live stream, the asset's ID, length, title, and status. The answers are cached in transients named cueflag_mux_<environment>_…: 12 hours when Mux knew the ID, 5 minutes for an asset that isn't ready yet (a video Mux is still processing, or one it couldn't process: that answer is never kept as the last good one), 6 hours when Mux didn't know the ID, 5 minutes after a failure (the last good answer is kept for 7 days and used meanwhile). <environment> is 12 characters of a hash of the token's ID, so what one token learned is never served under another. A page render and the progress route read only the cache: a miss schedules one background lookup (a WP-Cron event, cueflag_mux_lookup), at most one per ID every 5 minutes and 50 every 5 minutes for the environment. Pages of the picker's asset list are cached for 5 minutes. Deleting Cueflag removes all of it.

Signed detection. A playback ID the cache knows as signed signs the player, and one it knows as public is played unsigned, whatever its mark says (Mux refuses a token on a public ID). In the block, picking or typing a public ID turns "Signed playback" off. A cache miss changes nothing: the first page view after a new ID is added can still render an unmarked signed ID as unsigned (it doesn't play), and the next one, after the lookup has run, is right. The reverse holds too: a public ID in a player marked signed says "Session expired" until that lookup has run (choosing a video in the editor runs it at once). Such a page isn't kept by page caches (no-store headers and DONOTCACHEPAGE) until Mux has answered. A drm policy counts as signed too, but DRM isn't supported: editors get a note and it may not play.

The picker. "Browse Mux library" (the Video panel, and the empty block) opens a dialog, "Choose a Mux video": a search box (it filters what is loaded), a list of videos with length, created date, a "Signed" badge, and status, and "Load more". Only videos that are ready can be chosen. A video with several playback IDs asks which one. Choosing a signed ID turns "Signed playback" on and says so. A typed or picked ID is also looked up (after 600 ms, from 8 characters) and a signed answer does the same; nothing is looked up when the editor opens, and a failed lookup shows nothing (the ID still plays). Signed IDs show no thumbnail. In FluentCommunity's lesson editor the button shows only where wp.apiFetch exists; otherwise the ID field and the lookup of a typed ID are all there is.

Who may use it. Looking up an ID you typed needs only edit_posts. Browsing the library lists the whole Mux environment, so it needs edit_posts and a literal true from the cueflag_can_browse_mux filter, which starts at edit_others_posts: editors and administrators, not authors or contributors. On multisite, a token in wp-config.php is shared by the whole network (one saved on the settings page is that site's own), so by default an editor on any site can list the whole environment: narrow the filter by site or user, or give each site its own token (or none) with cueflag_mux_credentials. A user whose requests reach Mux may make 30 lookups and fetch 20 pages per 5 minutes; answers from the cache don't count. More than that is 429 cueflag_mux_slow_down.

The routes, both GET and for the editor only: /wp-json/cueflag/v1/mux/assets?cursor= and /wp-json/cueflag/v1/mux/playback/{id}. They answer with fixed fields only (asset ID, title, length, status, created time, and playback IDs with their policy; or policy, type, title, length, and status), never the token, its hint, or an error body from Mux. Titles are Mux's plain text, not escaped: show them as text. Errors: 401 cueflag_login (not logged in), 403 cueflag_forbidden, 503 cueflag_mux_off (no token), and fixed messages for what Mux said, such as "The Mux API token was refused." The editor is given window.cueflagEditor.mux = { configured, browse, lookup }: three booleans.

Rotating the token: add the new token's constants (or change the two values), check Settings → Cueflag says "Configured", then revoke the old token in Mux. A token with a different ID starts with an empty cache (the old entries expire; deleting the plugin removes them); changing only the secret of the same ID keeps the cache. If you revoke first, lookups fail until the constants change: the picker says "The Mux API token was refused.", and pages use the last good answers for up to 7 days.

## Captions from the block editor
For a Mux video that is ready, the block's "Captions" panel lists the video's subtitle tracks on Mux and, with a Read and Write token, adds and deletes them. Once Mux has a track it shows in the player's CC menu, and search and the captions transcript read it as they read Mux's own captions. Nothing is sent to Mux on save or in the background: a file goes only when someone picks it and presses "Send to Mux".

The list. Each track shows its name and language, where it came from ("Auto-generated by Mux", "Added in WordPress", "Uploaded elsewhere", or "Embedded in the video"), "SDH" when it is closed captions, its status (Processing, Ready, or Failed), and a Delete button. The panel checks every 5 seconds, for up to 3 minutes, while a track you added is processing. WP-Cron checks too, at 1, 5, and 15 minutes (the cueflag_mux_track_check event), so a page closed early still catches up. When a track becomes ready, or is deleted, the video's cached captions are cleared, so search and the transcript catch up.

Adding. "Add captions file" opens the media library. Pick one or more .vtt or .srt files. A dialog lists them. Each row has:

* A language, prefilled from the file name when it ends in a language code after a dot or an underscore (lesson.es.vtt, or lesson.es_.vtt, the name WordPress gives a second upload of lesson.es.vtt), otherwise from Settings → Cueflag → Mux and uploads → "Default captions language". The track's name is the language's own name ("Español").
* An SDH box, for captions that include sound descriptions for viewers who are deaf or hard of hearing.
* A choice when the video already has a track in that language (Mux's own auto-captions, a track Cueflag sent, or one uploaded elsewhere). "Replace it" deletes that track first and then adds the new one: the video has no captions in that language for about a minute. "Keep both" adds the new one beside it, under a different name you can edit, because names must be unique on a video. "Skip this file" leaves it out.
* "Remove", which drops the file from the dialog.

VTT goes to Mux as it is. SRT goes as it is too: Mux reads both. A file must be a .vtt or .srt attachment that isn't private (not trashed or private, not refused by Cueflag's .htaccess checks), at most 2 MiB, in UTF-8, and hold at least one cue. A file that fails any of these is refused with its own message before anything is sent or deleted.

Deleting. Delete asks first. A deleted track is removed at Mux, so it goes from every site that plays the video, and it can't be undone. Cueflag deletes only the track named in the request.

The "Captions file for search (optional)" field, which used to be called "Captions file (optional)", is now in this panel. It is still how you give a video that isn't on Mux its captions, and an override for one that is.

Read only. With a Read only token the panel still lists the tracks, but Add and Delete are off, with a note: "To add or delete captions from WordPress, replace the Mux token with one that has Read and Write permission." In Mux, make a new access token with Mux Video set to Read and Write, put its values in wp-config.php (see "Mux API and the picker"), and press "Check again" in Settings → Cueflag.

Who may. Listing tracks needs edit_posts, as looking up a typed playback ID does. Adding and deleting need upload_files, edit_post on the post being edited and, for each file, read_post on the attachment, plus a literal true from the cueflag_can_edit_mux_captions filter, which starts at current_user_can( 'edit_others_posts' ): editors and administrators, not authors or contributors.

For site owners: the check is per post but not tied to the video. A block that isn't saved yet has nothing that links its playback ID to the post, so anyone who passes the check may add or delete captions on any video in the Mux environment the token belongs to, not only on this post's video. The default suits a team of editors. If your editors shouldn't have that reach, narrow the filter (by user, by site on multisite, or to administrators), or leave the token read-only.

What Mux needs. Mux downloads the file from your site, so the file's address must be https and reachable from the public internet at a public IPv4 address. Cueflag refuses, with "Mux can't download files from this site", an address that isn't https, a local, or reserved name (.lcl, .local, .test, localhost, and the like), a host that doesn't resolve, or one that resolves to a private, reserved, or IPv6-only address. A site behind a login wall, IP allow list, or "under construction" plugin counts as unreachable too, though Cueflag can't see that: Mux's download then fails and the track shows Failed. So does a firewall that blocks visitors by name: Mux's requests call themselves "curl/7.43.0 (Mux)", and common rule sets (the 7G and 8G Firewall, which xCloud and other hosts offer) refuse any name with "curl" in it. Allow that name for the site, or at least for its uploads folder. A Local site on a laptop can't add captions. The video must be ready on Mux. A live stream's captions can't be changed.

Limits. Per user, in a 5 minute window: 120 lists, 10 adds (each of up to 10 files) and 20 deletes. Past that, the route answers 429 cueflag_mux_slow_down. Mux has its own limits, which Cueflag respects: when Mux answers 429, it waits and answers 503 cueflag_mux_rate_limited with Retry-After. One add or delete runs at a time per video: another waits up to about 6 seconds, then gets 409 cueflag_mux_busy. One add can take up to about a minute when Mux is slow, so a proxy or host with a timeout under 60 seconds may cut the editor's request; the panel then reloads the list and shows what really happened. A list asks Mux for the video, so each contributor who opens a Mux video in the editor causes a lookup (cached for 20 seconds). If your WAF or host rate-limits logged-in REST traffic, allow /wp-json/cueflag/v1/mux/tracks/ for editors, or the panel will show "slow down" errors while polling.

Which track plays. When a video has an uploaded track and a Mux auto-generated one in the same language, search and the transcript prefer the uploaded one. The player's own CC menu uses whatever track its HLS stack picks, which Cueflag doesn't control. Mux names its generated English track "English CC" (checked on a real asset: language en, text_source generated_vod), so a name can't tell it apart. With the Mux API set up, Cueflag learns which tracks Mux generated from the same lookup that gives it the video's length (no extra request), and matches them in the manifest by name and language. That match relies on Mux's documented rule that a subtitle track's name in the manifest is the track's name; it hasn't been checked against a real manifest with a generated track, so the name rule stays as a fallback. If the lookup hasn't run yet for a video with two tracks in one language, search and the transcript wait for it, for up to 5 minutes, rather than guess (the lookup runs from WP-Cron; if WP-Cron doesn't run, the name rule below decides after those 5 minutes). Without the Mux API, or until a lookup cached before 0.7.0 is refreshed (within 12 hours), Cueflag falls back to "generated" in the track's name, which doesn't catch "English CC": delete the track you don't want, or choose "Replace it" when you add a file. A track deleted or added since the last lookup is known within 12 hours, and search and the transcript keep their cached words for up to a week unless the track changes through the Captions panel. The Captions panel itself reads each track's source from Mux, so it lists Mux's track as "Auto-generated by Mux".

FluentCommunity's lesson editor shows the list, but adding and deleting are from the WordPress post editor: Cueflag has no post there to check.

Routes (editor only, all on cueflag/v1, so every answer is private, no-store, and noindex):

* GET /wp-json/cueflag/v1/mux/tracks/{playback_id}?post=: the list.
* POST /wp-json/cueflag/v1/mux/tracks/{playback_id}: add. A JSON body, { post, files: [ { attachment, language, name, sdh, replace, keep_both } ] }, with 1 to 10 files. The answer has one result per file, in order: a file's refusal is its result, and the others still go.
* DELETE /wp-json/cueflag/v1/mux/tracks/{playback_id}/{track_id}?post=: delete.

Errors: 401 cueflag_login, 403 cueflag_forbidden (or cueflag_mux_read_only), 503 cueflag_mux_off, and fixed messages for what Mux said. Mux's own words and the token are never passed on. The editor is given window.cueflagEditor.mux = { configured, browse, lookup, tracks, editTracks, readOnly, captionsLanguage, userLocale }.

Tracks stay at Mux. Uninstalling Cueflag doesn't delete any track it sent: they belong to the video on Mux. Uninstalling removes the cueflag_mux_track_check events, the lists of pending checks, and any edit lock left by a request that crashed.

## Uploading video from the block editor
A Cueflag Player block that has no video yet shows an "Upload a video to Mux" button. The author picks a video file, a dialog asks for its details, and the browser sends the file straight to Mux. It never passes through WordPress or the media library, so it doesn't count against the site's upload size or disk space. When Mux has made the video, the block gets its playback ID and shows Mux's progress ("Mux is receiving the video…", then "Mux is processing the video…", then "Ready.") until the video can play. You can save while it is still processing: the block keeps the playback ID. Nothing is sent to Mux until the author presses "Upload" in the dialog. It needs a Read and Write Mux token (see "Mux API and the picker"); with a token Cueflag knows is Read only the button isn't shown; otherwise the first upload says the token can't upload.

Who sees the button. In the post editor: someone who can upload files (upload_files) and edit that post (edit_post), and a literal true from the cueflag_can_upload_mux_video filter, which starts at current_user_can( 'edit_others_posts' ): editors and administrators, not authors or contributors. In FluentCommunity's lesson editor: the same upload_files and filter check, and FluentCommunity must let the person manage that lesson's course, as it does for its own lesson routes (an active profile with course creator access, then a site admin of FluentCommunity or an admin of the lesson's course, or the course creator who made it). The button shows only on a block with no playback ID. Every upload costs Mux storage and encoding, so the default is editors and administrators. For site owners: the check is per post or lesson and isn't tied to a video (there isn't one yet), so whoever passes it may upload any number of videos to the Mux environment the token belongs to, up to the limits below. Narrow the filter if that is too much.

The dialog. It shows the file's name and size, then:

* Title: the file name without its extension, to change.
* Creator ID and External ID: both blank, both optional. Leave them blank unless you use them.
* Title, Creator ID, and External ID are kept with the video in your Mux account as its title, creator ID, and external ID. Mux may show them in players, so don't put private details in them. Title may be up to 512 characters, the two IDs up to 128. Blank fields aren't sent.
* Playback: Public or Signed. It starts as "Playback for uploaded videos" in Settings → Cueflag → Mux and uploads (Public). Signed can be chosen only when a signing key is set up (see "Signed playback"); without one it is disabled, with a note.
* Quality: Basic or Plus, starting as "Quality for uploaded videos" (Basic). Premium isn't offered.
* Also make an MP4 copy: starts as the setting (off). It asks Mux for an MP4 at the highest resolution. (Mux offers a capped 1080p copy only through a setting it has deprecated.) Checked on a real upload: the copy shows on the asset in Mux as one static rendition, resolution highest, ext mp4, status ready once Mux has made it.
* Generate captions: starts as the setting (off). With it on, a language list offers the languages Mux can caption, and "Detect the language". The list starts at the "Default captions language" setting's language when Mux offers it, else Detect. Checked on a real upload: for English, Mux names the track "English CC" (language en, text_source generated_vod), and the Captions panel lists it as "Auto-generated by Mux" (see "Which track plays" under "Captions from the block editor").

The dialog refuses a file over "Largest video upload" before anything is sent. The file picker lists video and audio files. The largest-file limit is checked from the size the browser reports; the bytes go straight to Mux, which sets no limit of its own that it documents, so Cueflag can't check them. Treat the limit as a guard against mistakes, not against someone who may upload.

While the file is sent. The block shows a progress bar and a Cancel upload button. A dropped connection is retried by the browser's uploader on its own while the page stays open ("Connection lost: waiting to continue"). Leaving the page mid-upload (closing the tab, reloading, going to another page) makes the browser ask "Leave site?". If the author leaves anyway, Cueflag stops the upload and asks Mux to cancel it, so Mux makes no video from it. There is no resume after a reload: the author starts again. If the file had already finished reaching Mux, the cancel is too late, and Mux keeps the video. If the cancel can't be confirmed (Mux or the site doesn't answer, or a limit is hit), the block says "Cueflag stopped sending the file, but couldn't confirm the cancel with Mux. If the video appears in your Mux library, you can delete it there."

Following it. After the last chunk the block checks the upload every 2 seconds for up to 2 minutes until Mux has made the video, then every 5 seconds for up to 15 minutes while Mux processes it. When a check is told to wait (the per-user limit, or Mux's own), the block says "Pausing the status checks for a moment" with a countdown, and the wait doesn't count against those times.

When it's done. If Mux can't process the file, the block says so and its playback ID is cleared; the failed video stays listed in your Mux account. If the author picks another video for the block meanwhile, the uploaded video isn't put in it: the block says the upload finished and the video is in your Mux library. Mux keeps the videos it made if Cueflag is deactivated or removed, and Cueflag can't delete a video at Mux. Delete test uploads in the Mux dashboard. A video Cueflag started is marked at Mux with the passthrough value cueflag:upload:<user ID>.

Known limits.

* Removing the block, switching to the Code editor, or wrapping the block in a Group while a file is being sent cancels the upload.
* FluentCommunity's block editor opened without a lesson shows no button: there is nothing to upload to.
* Cueflag remembers each upload it starts in a transient for its time limit plus 2 hours, so it can check progress and cancel it. A site with an object cache that evicts it mid-upload (a full or restarted cache) means progress and Cancel can no longer follow the upload: the block says "Cueflag lost track of this upload. If it finished, the video is in your Mux library: check there before uploading again." Cancel on such an upload stops the browser sending, but can't ask Mux to cancel it, and the block says the cancel couldn't be confirmed.
* A page that sends nothing but the login cookie, without WordPress's REST nonce, counts as logged out, and the routes answer 401. The editor sends the nonce.
* The dialog takes one file at a time.
* An upload times out at Mux after 6 hours. One still being sent then shows "The upload failed" (the connection fails); only an upload whose send had finished, and which Mux then reports as timed out, says "The upload took too long and Mux closed it."

What the browser connects to. The editor loads the sender (cueflag-upload.js, about 8 KB gzipped) only when an upload starts. It then sends the file straight to Mux's upload address, which Mux gives for each upload. A Content Security Policy from a security plugin or firewall must allow it in connect-src, or the upload fails with "The upload failed" and the browser console shows a CSP error. Allow the address Mux's upload URL has (check the browser's network tab for the failing request). Mux's CORS answer must also match the editor's origin: Cueflag asks for the page's own origin, never "*".

Settings (Settings → Cueflag → Mux and uploads; site-wide, no block or shortcode changes them):

* Playback for uploaded videos: Public (the default) or Signed. Signed is disabled until a signing key is set.
* Quality for uploaded videos: Basic (the default) or Plus.
* Ask Mux for an MP4 copy of each uploaded video: off.
* Ask Mux to generate captions for each uploaded video: off. The language starts as "Default captions language".
* Largest video upload, in GB: 10 by default, from 1 to 1000.

Whoever uploads can change the first four for that video in the dialog.

Filter: cueflag_can_upload_mux_video( bool $allowed, int $user_id, int $post_id, int $lesson_id ). It starts at current_user_can( 'edit_others_posts' ). Only a literal true allows, and never for someone who can't upload files, or who can't edit the post (or manage the lesson's course). $post_id is the post being edited and $lesson_id the FluentCommunity lesson, one of them each time; both are 0 when the editor only asks whether to show the button. It is not bound to a video: a user it allows may upload any number of videos.

Routes (editor only, all on cueflag/v1, so every answer is private, no-store, and noindex):

* POST /wp-json/cueflag/v1/mux/uploads: start. A JSON body, { post or lesson (one of them), origin, size, title, creator_id, external_id, policy, quality, mp4, captions }. origin is the editor page's own origin and must match this site's admin or home address; size is the file's bytes. The answer is { id, url, timeout }. The url is the permission to upload a file into your Mux account until the upload times out, so treat it as a secret: it is given once, to the person who asked, never stored or logged by Cueflag, and never in the block. Per user, in a 5 minute window: 6 starts.
* GET /wp-json/cueflag/v1/mux/uploads/{upload_id}: where the upload is, { status, … }. It answers only the person who started the upload, and never the URL. 240 reads per user per 5 minutes.
* DELETE /wp-json/cueflag/v1/mux/uploads/{upload_id}: cancel an upload that is still waiting for its file. It takes nothing but the path, so it can be sent as the page unloads. 20 cancels per user per 5 minutes. A cancel that comes too late (the file is in, or the upload is over) is 409 cueflag_mux_too_late.

Errors: 401 cueflag_login, 403 cueflag_forbidden or cueflag_mux_read_only, 413 cueflag_mux_too_large, 400 for a bad origin, a field that is too long, or a signed upload without a signing key, 429 cueflag_mux_slow_down, 503 cueflag_mux_off, cueflag_mux_rate_limited, or cueflag_mux_not_kept (Cueflag couldn't keep a record of the upload, so it was cancelled and its URL never given), and fixed messages for what Mux said. Mux's own words and the token are never passed on. The editor is given window.cueflagEditor.mux with upload, uploadDefaults, signing, and uploadLanguages in addition to the Captions panel's fields, and, only when the user may upload, uploadModule, restRoot, and restNonce.

## Live streams
For a Mux live stream, set the stream type: the block's "Stream type" (under Advanced), [cueflag playback_id="…" mode="live" /], or 'mode' => 'live' in cueflag_player(). Anything but live (any case) is on demand. Cueflag never detects or switches the type: whatever starts the stream (another plugin, say) passes the mode, and changing the mode when the stream ends is that code's job.

A live player has play, the LIVE button (press it to catch up to the live edge), volume, captions, quality, and audio settings, Picture in Picture, and fullscreen. Off: the time bar, the 10-second buttons, time display, playback speed, and the seek keys, chapters, Search, the transcript, back to start, and [cueflag_time] stamps (a live player never pairs with them), and lesson completion (a live block never counts toward it). Mux Data is told the stream is live. There is no seek bar for the stream's recent past yet.

A live stream can be signed too: both settings together. Its tokens last 6 hours and are applied at once on refresh. Signed live has not been tried against a real live stream.

## Autoplay and Loop
Both are per player and off by default: "Autoplay (muted)" and "Loop" in the block's Playback panel, or [cueflag playback_id="…" autoplay="on" loop="on" /]. In a player that reads its video from a custom field they are for the default video only (see "Custom fields and page templates").

Autoplay starts the video without sound the first time a quarter of the player is in view. The viewer turns the sound on with the player's volume button. It doesn't start for a visitor whose device asks for less motion, or where the browser refuses (a phone saving power, say): they see the usual play button.

Until the viewer does something with the player (a click, a key, the volume, a chapter, or transcript line), an autoplaying video is not treated as watched: it saves no progress, doesn't resume, doesn't count toward a lesson, sends no cueflag:ended event, doesn't pause another player, and never becomes the mini player. From then on it is an ordinary play, and it resumes where the viewer left off last time, if they had. Mux Data does count an autoplay as a view.

Loop starts the video again each time it ends. Each end still counts as one, for progress and lessons. It does nothing on a live stream.

## Languages
Cueflag's text is ready to be translated (text domain: cueflag): the settings, the block, and its dialogs, and what viewers read. The player's own controls (play, captions, speed, quality) are Video.js's, which brings about 50 languages. They follow the language of the page, which WordPress sets from Settings → General → Site Language, so they need nothing from you. Pages written right to left work too.

## Progress and resume
Cueflag remembers where each viewer stopped and which parts they watched. It is on by default: Settings → Cueflag → Player, "Resume where the viewer left off", or per player (the block's Resume, [cueflag resume="off"]). A live stream keeps no progress. The speed menu also offers 3×.

What is stored, and where:

* In the browser, for everyone: localStorage, under a key made of the site and the account (cueflag:progress:<site>:<account>; a visitor's account is "v"). For each video it holds the position, the length the player reported, the watched ranges, and the last version the server confirmed. At most 200 videos are kept (the oldest is dropped first) and 100 ranges per video. Nothing else expires it. If the browser blocks or fills its storage, playback carries on and progress is kept in memory for that page only.
* On the server, for logged-in members only: the table {prefix}cueflag_progress, one row per member and video (the video is its media key: mux: and the playback ID, bunny: with the pull zone and video ID, or file: and a hash of the address; not a post or lesson). A row holds the position, the length, and whether it came from Mux or the viewer's browser, the watched ranges and their total, when 95% was watched, a version number, when the row last changed, and a credit clock (see below). Times are tenths of a second. The table is created on the first request after the plugin is installed or updated, never on an ordinary page view afterwards; if creating it fails, progress is off and Cueflag tries again after an hour.
* Visitors' progress stays in their browser. It is never uploaded, and never moved to an account when the visitor logs in: on a shared browser it can't be tied to the person who logs in. Keys are per account, so two people sharing a browser don't see each other's.
* Progress is kept on your site and never sent to Mux.

Whose. Settings → Cueflag → Progress, "Save what signed-in members watch", is on at first. Each person can be set differently under "Watch history" on their WordPress profile (Users → the person): the site's default, on, or off. They can change it there themselves.

Members who never see their WordPress profile (a site may keep them out of wp-admin) need the choice on a page they do see: put the "Cueflag Watch History" block, or [cueflag_history], on an account page, say. A signed-in member sees whether their history is on, what that means, and a button that changes it, for themselves only. Visitors see nothing there. Turned off, it stays off for them whatever the site's setting becomes; turned on again, they follow the site's setting, or stay on where the site has it off. FluentCommunity's lesson editor offers the block too.

With it off:

* nothing is saved or read on the server for them. A page they already have open stops at its next report, normally within a minute of playing, and forgets what it noted. If it is closed or loses its connection before that, what it noted since its last report may be sent once history is on again;
* what they watch from then on resumes in the browser they watch it in, as a visitor's does. That copy is kept apart from the one before, so it is never sent, even after history is turned on again, and a video they were halfway through starts from the beginning once;
* Mux Data, if you use it, gets no viewer ID for someone whose own choice is off;
* a FluentCommunity lesson that counts seconds watched asks them for the video to be played to its end instead (skipping there counts);
* what was saved before stays until it is erased, or deleted by "Delete saved progress". FluentCRM's Videos tab says that history is off for them.

From code: the user meta key cueflag_history is on, off, or absent for the site's setting (history in cueflag_settings).

Privacy tools. Tools → Export Personal Data and Erase Personal Data cover the saved progress and the FluentCommunity lesson records (which lesson videos were finished, and lessons the student marked incomplete). Erasing those doesn't undo a completed lesson, which FluentCommunity keeps; one that isn't completed asks for its video again. A person's own watch history choice is exported but not erased, so that an "off" goes on being followed. Settings → Privacy → Policy Guide has suggested text for your privacy policy, written from your Cueflag settings as they are now.

How long: a server row has no expiry unless you set one: Settings → Cueflag → Progress, "Delete saved progress", can delete a viewer's progress in a video they haven't watched for 6, 12, 24, or 36 months, and says beside each choice how many saved positions that would delete now. It is off at first, runs once a day, and can't be undone. A viewer who comes back later starts that video from the beginning (unless their browser still remembers), and seconds they had watched toward an unfinished seconds-mode lesson are gone; a completed lesson stays completed, because FluentCommunity keeps that. A row also goes when the member's account is deleted, when it is erased with WordPress's Erase Personal Data tool, or when Cueflag is deleted from the Plugins screen (the table is dropped). Resetting a student's FluentCommunity course progress clears the watched seconds of the videos of the course's seconds-mode lessons (their saved position stays); deleting a lesson keeps rows, since a video can be used elsewhere. Cueflag adds an exporter and an eraser, "Cueflag video progress", to Tools → Export Personal Data and Erase Personal Data (group "Video progress": the video, position, seconds watched, and when it was completed). On multisite they act on the current site's table. A browser's copy is out of the site's reach: say in your privacy policy that the player keeps viewing progress in the visitor's browser, which they clear by clearing site data.

Who sees it. Settings → Cueflag → Progress adds it up for each video. With FluentCRM active, a contact's profile there has a Videos tab: the 100 videos that person watched last, how much of each, where they left off, the day they finished it, and the day they last watched it. It is for whoever may read contacts in FluentCRM, and only shows; nothing can be changed there. It needs the contact to have a user account on the site, because viewers who aren't signed in have their progress in their own browser only, and it lists only what Cueflag saves: videos with resuming on, or in a lesson that counts seconds watched. Resetting a student's FluentCommunity course progress clears the watched share and the finished day. A title comes from Mux, Bunny, YouTube, or Vimeo; a video without one shows its ID, and a file or stream link shows as that. FluentCRM shows the tab to its users: mention it in your privacy policy if you describe who sees viewing data.

When it saves. The player follows the video's own time events. The browser copy is saved at most every 5 seconds and on pause. A member's is sent to the server every 60 seconds while playing (when there is something new), on pause, at the end, when the tab is hidden, and when the page is closed (with sendBeacon, whose body carries the nonce). A seek, a jump of more than 1.5 seconds at the current speed, or a step back starts a new range, so time that was skipped is never credited, and neither is the reload of a signed player's token.

What the server accepts. GET and POST /wp-json/cueflag/v1/progress/{ref}: members only (a visitor gets 401 cueflag_login), authorized with the player's sealed reference and the purpose progress, so the video, post, and lesson are the ones the page was rendered with, and WordPress's rules and every cueflag_can_view callback run again. The user comes from the session and the video from the reference. Only a report's version, position, length, ranges, and "ended" are read, in a body of at most 16 KiB; a completed flag, a watched total, or a user in the body is ignored. Two limits protect it:

* Credit: the server credits at most 3 seconds of video per second of its own clock (the fastest speed in the menu is 3×), counted from the row's first credit, plus 30 seconds to start. Whatever it leaves out isn't lost: the browser keeps its ranges and sends them again later.
* Position: it is taken only when the report's version is the one the server has, so an older tab can't move it back. Watched ranges are merged from every report, and only grow.

The answer is { version, position, duration, watched, completed, ranges } in seconds. Other answers: 400 cueflag_bad_progress, 403 cueflag_history_off (this member's watch history is off), 404 cueflag_no_progress (a live stream, or a video that isn't a Mux one), 503 cueflag_busy (with Retry-After), 503 cueflag_progress_off (the table isn't there) and 500 cueflag_progress_error (a database failure). Like the other routes it is private, no-store, and noindex, and defines DONOTCACHEPAGE.

Resume. On the page's first play, a saved position past 5 seconds and before 95% of the video is where it starts, and a small "Resumed at 12:34" note with a "Start over" button shows at the top left for 8 seconds (it waits while the pointer or focus is on it, and goes on any seek). A seek before the first play, from the slider, a chapter, search, the transcript, or a [cueflag_time] stamp, cancels the resume. After the video ends, or past 95%, the saved position is 0. A member on another device resumes there too.

Length. With the Mux API set up, the length comes from Mux. Without it, Cueflag pins the first plausible length (1 second to 12 hours) a viewer's browser reports for that video, and later reports can raise it by at most 1 second per save. See "Completion" under FluentCommunity lessons for what that means.

Speed and captions. The speed and the captions on/off a viewer chooses in one video are used for their next one, on any page of the site. The choice is kept in that browser only (localStorage, cueflag:choices), is never sent anywhere, and has one switch for the site: Settings → Cueflag → Player, "Use the speed and captions the viewer chose in their last video". A viewer who never chose gets the player's own settings. A muted autoplay runs at normal speed until the viewer takes over.

Who watched what. Settings → Cueflag → Progress lists each video with progress on the server: how many signed-in viewers watched some of it, how many finished (at least 95% watched), how much they watched on average, and when it was last watched. Visitors who aren't signed in aren't counted: Mux Data covers them.

For integrations: cueflag_can_view runs for progress with the purpose "progress" (see "Signed playback"), cueflag_progress_required (below) can keep a player's progress on with Resume off, and cueflag_progress_mux_duration can supply Mux's length from your own cache (in deciseconds, never with a request to Mux).

## Sticky mini player
When a video is playing and scrolls more than half out of view, it becomes a small player in the bottom corner (the right corner, or the left in right-to-left languages), so it keeps playing in view. On by default: Settings → Cueflag → Player, or per player (the block's Sticky mini player, [cueflag sticky="off"]).

* Only on screens at least 640 px wide and 30rem tall (a phone, or a phone turned sideways, never sticks), not in fullscreen or Picture in Picture, not while a signed player's "Session expired" notice shows, and not in print.
* Only the player that played most recently. Starting another hands it over.
* Once stuck, it stays stuck while paused. It goes back when it is at least half in view again, when it is closed, or when another player starts.
* A bar above the mini player has "Back to video" (scrolls the player's place into view; it keeps playing) and "Close mini player" (a 44 × 44 px button). Close pauses the video, returns it, and keeps it from sticking again until it is played again. Escape inside the mini player does the same, unless it first closes a menu or tooltip that is open.
* Focus: going stuck or coming back never moves it. Close moves it to the player's play button in its place, only if it was inside the mini player.
* Nothing moves in the page: the player is pinned with CSS, so the video, its captions, a transcript's pairing, and focus stay as they were, and the player's place keeps its 16:9 shape. Captions stay above the mini player's controls. No transitions with reduced motion.
* It works in the FluentCommunity portal, above the portal's dialogs. To change the stacking, set --cueflag-sticky-z (default 99999) in your own CSS, for example .cueflag { --cueflag-sticky-z: 1000; }. --cueflag-sticky-width (default min(22rem, 40vw)) and --cueflag-sticky-gap (1rem) work the same way.
* Known gaps: the mini player is not checked against iOS Safari's own fullscreen player on a real device, and a video that ends while stuck stays in the corner until it is closed or scrolled back into view.

## FluentCommunity lessons
With FluentCommunity active, put the "Cueflag Player" block in a lesson's body, in FluentCommunity's lesson editor, and the lesson plays it in the course portal. Tested with FluentCommunity 2.19.0. FluentCommunity's hooks are internal and may change: if one goes missing, unsigned players still play in lessons (no longer bound to the lesson, see below), signed ones are refused, the editor may lose the block, and completion can go wrong either way. A lesson with a counting Cueflag video may stay locked, because nothing reports that the video ended, or it may unlock without the video. If the portal's small script (cueflag-fc.js) is missing from the plugin's build, Cueflag doesn't lock lessons at all.

Completion, in "playhead mode": a lesson whose body holds a Cueflag video can be completed only after the student has played that video to its end. The Complete button stays locked, with FluentCommunity's own label and tooltip, and a note under the video says "Watch this video to the end to complete this lesson." It becomes "Video watched" when the end is reached, and says so, plainly, if saving it fails. The server enforces it: FluentCommunity's own completion request is refused until the end has been recorded.

* Only the first counting video is required. That is the first Cueflag block in the lesson whose "Counts toward lesson completion" isn't Off and which has a video. Later blocks never count, and a block set to Off is passed over. In a playlist it is the other way round: its last counting video is the required one, because FluentCommunity goes on to the next lesson once this one is complete, and the note under the playlist names that video.
* Settings, in Settings → Cueflag → Lessons (shown with FluentCommunity active): "Lessons with a Cueflag video can be completed only after the video plays to its end" and "Complete the lesson automatically when its last video ends", both on by default; "Completion measure" ("Plays to the end", the default, or "Seconds watched") and "Threshold (%)" (1 to 100, 70 by default). The first switch is the default for each block's "Counts toward lesson completion": with it off, only blocks set to On count, in either measure. Automatic completion has FluentCommunity mark the lesson complete a few seconds after the required video ends, as if the student had clicked. On a lesson that also has FluentCommunity's own FluentPlayer gate, it also needs that lesson's own auto-complete setting.
* Each block has "Counts toward lesson completion" (Lesson completion panel): Site default, On, or Off. Off lets a lesson hold a trailer or an extra clip without locking it. It also has "Completion measure" (Site default, Plays to the end, Seconds watched) and "Completion threshold (%)", which win over the site's for that block.
* A lesson the student has already completed counts as done: there's no "watch" note.
* Course admins aren't locked: FluentCommunity shows them "Edit Lesson" and no Complete button.
* If the lesson also holds a FluentPlayer video with FluentCommunity's own gate, the server enforces both: it refuses completion until the FluentPlayer video meets FluentCommunity's own rule and the Cueflag video has played to its end. But don't put a FluentPlayer video and a counting Cueflag video in the same lesson: FluentCommunity's own script may unlock the Complete button as soon as the FluentPlayer video is watched, and the student's click is then refused until the Cueflag video ends.
* A student who un-completes a lesson they had completed can complete it again by hand without watching again, in both measures, and it never completes itself for them afterwards (the lesson shows no note and no automatic completion). Cueflag keeps the pass for that: user meta cueflag_fc_manual_<lesson ID> = 1, and the record below when FluentCommunity's completion was the only evidence. A lesson whose required video was replaced since is locked again (the new video is required). Un-completing a lesson that wasn't completed changes nothing.
* Resetting a student's course progress clears both records for each lesson and, for the course's seconds-mode lessons, the watched seconds of their videos (the saved position stays). Deleting a lesson clears every student's two records for it, but keeps progress rows (see "Progress and resume"). Deleting Cueflag removes both kinds of user meta. The "watched" record is user meta, cueflag_fc_ended_<lesson ID>, holding the video's media key.

Playhead mode is a convenience. It can't prove that anyone watched: a student can skip to the end of the video, and nothing the browser reports can show attention. It stops a student clicking Complete without opening the video; it doesn't stop one who wants to get past it.

Completion by seconds watched is a meaningful restriction, but not proof of attention. The lesson can be completed once the server has credited at least the threshold's share of the video's length (rounded up). Skipping ahead earns nothing, and reaching the end doesn't waive the threshold: in this measure "ended" is ignored. The server decides from the member's progress row alone (see "Progress and resume" for what it credits, at most 3 seconds of video per second of real time), and FluentCommunity's completion request is refused until it passes. POST /wp-json/cueflag/v1/fc/ended in this measure re-derives everything as before, then checks the row: not enough is 409 cueflag_fc_not_enough with { watched, needed } in seconds, read from the row. What it can't do: telemetry can't tell a student who is paying attention from one who lets the video play in a background tab, or who uses a script that sends plausible play events. Treat it as a barrier to skipping, not a measure of learning. Without the Mux API the length is whatever the viewer's browser reported first (see "Progress and resume"), so a student with developer tools can report a very short video and pass quickly; set up the Mux API for lessons that matter, and the length comes from Mux and can't be moved. The note under the video says "Watch at least 70% of this video to complete the lesson." followed by "3 of 9 minutes so far." (in seconds for a video under two minutes): the numbers change quietly, and only a change of state, or a failure to save ("Your progress couldn't be saved yet. It will try again.", then "Reload the page to keep saving your progress." when it has given up for the page) is announced. A lesson whose progress table is missing can't be completed in this measure; Settings says so.

Other things to know:

* Only the block counts. A [cueflag] shortcode in a lesson plays only when the lesson's author can edit_posts, and it never counts toward completion.
* A transcript or captions file attached to a player in a lesson must be publicly viewable: a file Cueflag would refuse for a post is refused here too.
* Search, the transcript, and the video's tokens in a lesson are bound to the lesson: the reference holds fc_lesson:<id>, and every request asks FluentCommunity again whether this viewer may open that lesson (FluentCommunity's own rule, sequential locks included). Leave the course, lose access, or have the lesson unpublished, and they stop working on the next request; a free-preview lesson keeps working for visitors only while it is a free preview. A lesson's references also go through your cueflag_can_view callbacks, after the lesson check. Each request also checks that the lesson's body still holds the video: so a playback ID that only exists because a cueflag_resolve_media callback filled it in doesn't work in a lesson. Put the ID in the block.
* Signed videos work in lessons: FluentCommunity's lesson access is the yes, and the tokens are refreshed against it. A lesson page is made for each viewer, so it is never page-cached. If binding fails (FluentCommunity drops or renames the hook Cueflag uses to learn which lesson it is rendering, fluent_community/course/lesson_access_info, or renders a lesson body without it), a signed video in the lesson shows "This video isn't available to you." rather than playing unbound, and so does one the Mux API hasn't looked up yet (it may be signed): Cueflag refuses any such video that isn't bound to a lesson when it renders in the_content during a REST request with no post, or during one of FluentCommunity's own REST requests, which is how FluentCommunity renders lesson bodies. On a site with FluentCommunity active, that also refuses a signed video another plugin renders through the_content in a REST request with no post.
* After the upgrade to 0.4.0 a lesson that was open needs one reload, and a page cache that held lessons' references (or any page cached with an older reference) shows "This page is out of date. Reload it…" once. Purge it.
* The portal loads a small script (about 8 KB) on every portal page. The player (about 1 MB) and its stylesheet load only when a lesson shows one. It works in FluentCommunity's headless and classic portal modes.
* FluentCommunity's lesson editor doesn't load WordPress's block definitions, so Cueflag hands it its own block's definition by hand.
* The Captions panel in that editor lists a video's tracks but can't add or delete: do that from the WordPress post editor.

Troubleshooting: if students report that a lesson's Complete button never unlocks after the video ends (or, in seconds mode, after they watched it), turn off "Lessons with a Cueflag video can be completed only after the video plays to its end" in Settings → Cueflag → Lessons. Lessons can then be completed with FluentCommunity's own button, and players still play. A CDN that serves the plugin's scripts from its own host (LiteSpeed's QUIC.cloud, say) is handled: the portal script accepts the player's files from the host it was itself loaded from.

## Compatibility
* xSpeed Cache: its static page cache is recognised, so uploaded transcript and captions files are still read. Known bug before xSpeed Cache 1.5.1: its "lazy videos" option holds a video's source until the video is near the screen, and never released a player that started off-screen (the video sits in a shadow root and takes a blob: source), so such a player shows "waiting" forever. Update to xSpeed Cache 1.5.1 or later; on older versions turn "lazy videos" off. xSpeed Pro hasn't been checked.
* LiteSpeed Cache: its "Cache REST API" setting is on by default and caches visitors' REST answers. Cueflag's routes define DONOTCACHEPAGE, which it honours, so search, transcripts, and tokens aren't cached.
* Other page caches honour DONOTCACHEPAGE; see "Options and constants".

Uploaded files and .htaccess. Cueflag reads an uploaded transcript or captions file from disk only when the web server would serve it to everyone, which it judges from the site's root .htaccess. A rule it can't read exactly counts as an access rule, and the file is treated as private ("This transcript isn't available"). These common rules are now recognised, each only in its usual shape, and only in an .htaccess above the uploads folder:

* Page caches that rewrite requests to a cached .html file under wp-content/cache: xSpeed Cache, WP Rocket, and W3 Total Cache (including 2.10 and later, which name the path through environment variables).
* An HTTPS redirect of the form RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L] (the host may also be %{SERVER_NAME} or this site's own), which leads to the same path. In a .htaccess below the site root only the %{REQUEST_URI} form counts.
* A refusal for every path, RewriteRule ^.* - [F], bound to conditions on the query string, request method, user agent, or address only (Solid Security's, now Kadence Security's, banned user agents are one), or on a REQUEST_URI pattern that can't match the file's path. A refusal that tests cookies, the referer, the request line, or the file name still counts as private.
* The multisite rules (subdirectory and subdomain): after WordPress's -f [OR] -d guard that stops for real files, later rules are skipped; rules before the guard still count. The guard is ignored if the file has <If>, <Limit>, or <Files> sections that rewrite, if it sits outside <IfModule mod_rewrite.c>, or if an earlier S= flag could skip it.

Anything else that looks like an access rule still makes the files private, on purpose. If you see that, return false from cueflag_upload_is_private for your uploads (see "Filters"), or give the file as an https link or a media library ID that isn't read from disk.

## Settings
Settings → Cueflag has a tab for each group. Each tab has its own Save Changes button and saves only what is on it, so save before you go to another. A tab has its own address, to link to or bookmark: options-general.php?page=cueflag&tab=mux (search, mux, sources, lessons, progress, analytics, or help; without tab it is Player).

Player:

* Accent color: the play button, progress bar, and highlighted menu items. "Use the skin's default color" clears it.
* Title: Hide (the default), Mux title, or Custom (each player's own title, else the Mux title).
* When a video starts: captions on, pause other players, resume where the viewer left off, use the speed and captions the viewer chose in their last video (see "Progress and resume"). All on.
* While it plays: the sticky mini player. On. See "Sticky mini player".
* When it ends: return to the start. On.

Search and transcripts:

* Show a Search button on players. On.
* Offer a transcript under each player. On. It uses the video's captions when no transcript file is set.
* Load transcripts: When opened (the default), When scrolled into view, or With the page. With the page puts the words in the page for search engines, and costs page weight: about 33 KB gzipped for a 9,000-word training.
* Show the time in front of [cueflag_time] timestamps. On.
* Tell Google and other search engines about public videos. On. Each player then says what its video is called, its picture, date, and length, and its chapters, so a search result can show the video and link to its moments (those of the page's first player only, as the links open that one). It is part of the player's own code, so a membership plugin that hides the player hides it too. Only for visitors who aren't logged in, and a public video on its own post or page; never for a signed video, a FluentCommunity lesson, a live stream, a post with a password, a widget, or a player inside a members-only shortcode. Search engines decide what they show. Turn it off if an SEO plugin already describes your videos.

Mux and uploads:

* Mux API: "Configured (token …xxxx)", or what is missing, and whether the token is Read and Write, Read only, or unknown, with a "Check again" button. The token goes in wp-config.php, or is saved here. See "Where to keep keys".
* Signed playback: whether the signing key is set up, the last four characters of its ID, and a Test button that asks Mux for one of your signed videos with it. The key itself goes in wp-config.php, or is saved here. See "Signed playback".
* Minimum role for signed videos: Editor. Signed videos, Mux's and the private Bunny library's, play only in posts by authors with this role or a higher one. See "Signed playback".
* Uploads: Playback for uploaded videos (Public), Quality for uploaded videos (Basic), an MP4 copy (off), generated captions (off) and the largest video upload (10 GB, from 1 to 1000). See "Uploading video from the block editor".
* Default captions language: the language the Add captions dialog offers when a file's name doesn't say. It starts as the site's language. See "Captions from the block editor".
* Cueflag video box (needs Advanced Custom Fields): the post types whose posts get one. None at first. See "Custom fields and page templates".

Other sources: for Bunny Stream, the pull zone (vz-…, the first part of the library's CDN hostname) and the library ID, both empty at first; whether each key is set up; which service an upload starts with (Mux); and Check, which says whether the library is private and plays. See "Other video sources".

Lessons (only with FluentCommunity active): completion only after the video ends (on), automatic completion (on), completion measure (plays to the end) and threshold (70%). See "FluentCommunity lessons".

Progress: whether signed-in members' watch history is saved (on), how much progress is saved and the space it takes, whether to delete it after a time without watching (Never), and what viewers watched. See "Progress and resume".

Analytics: send playback analytics to Mux Data (off on a new site), allow Mux Data cookies (off), Mux Data waits for consent (off). See "Analytics and consent".

Help: how to write the shortcode, links to a player, and the constants and filters for developers.

Each block or shortcode can override the settings on Player (but the accent color and the viewer's own speed and captions), Search and transcripts (but the time in front of timestamps, which each [cueflag_time] can change with stamp), and Analytics. The ones on Mux and uploads, Other sources, Lessons, and Progress are site-wide (a block has its own "Counts toward lesson completion", measure, and threshold). A player can turn Mux Data and its cookies off, not on, and can turn "Mux Data waits for consent" on, not off.

Upgrading to 0.5.0: Resume and Sticky are on by default, so existing players gain both. Turn either off in Settings → Cueflag, or per player. FluentCommunity lessons keep "Plays to the end" until you switch the measure.

Upgrading from 0.1.0: search and the transcript under the player are on by default, so existing players gain a Search button and, when the video has captions, a transcript built from them. Turn either off in Settings → Cueflag, or per player.

### Editing settings from code
The settings are one option, cueflag_settings, an array. Change one key with WP-CLI:

    wp option patch update cueflag_settings search 0

The keys: accent_color (a hex color, or empty for the skin's), title_display (hide, mux, or custom), transcript_load (open, visible, or eager), fc_completion (playhead or seconds), fc_threshold (a number, 1 to 100; anything else is 70), and the on/off keys captions_default, back_to_start, pause_others, time_stamp, video_details, search, transcript_below, resume, sticky, history, fc_require_end, fc_auto_complete, mux_data, mux_data_cookies, mux_data_consent, upload_mp4, and upload_captions. Also upload_policy (public or signed), upload_quality (basic or plus) and upload_max_gb (a whole number, kept between 1 and 1000; anything that isn't a number is 10). And signed_role (administrator, editor, author, or contributor; anything else is editor).

patch update only changes a key that is already stored, and settings saved by 0.1.0 have no search, transcript_below, time_stamp, or transcript_load key. patch insert works either way, so prefer it:

    wp option patch insert cueflag_settings search 0

A site that never saved the settings page has no option at all: save Settings → Cueflag once, or write the whole array:

    wp option update cueflag_settings '{"search":false}' --format=json

A key that is absent from the stored array means its default. A full array written from code therefore resets every key it leaves out. When the settings page saves (or anything saves with Cueflag's sanitizing running), an absent key keeps its stored value instead.

Values are read on every use, so anything stored is cleaned then: 0, false, no, off, and empty are off, and any other value is on. mux_data and mux_data_cookies are on only for 1, true, yes, or on (any case): anything else is off. mux_data_consent is the reverse: 0, false, no, off, and empty are off, and anything else, an unrecognised word included, is on. An unknown title_display or transcript_load means the default, and so does an accent color that isn't a hex color.

## Analytics and consent
Mux Data reports playback to Mux. On a site that installs Cueflag for the first time it is off until you turn it on in Settings → Cueflag → Analytics (before 0.10.0 it started on; updating from 0.5.0 or later changes nothing). Cookies are off at first. What it receives:

* from Cueflag: the video's playback ID and title, the player name (Cueflag) and version, the stream type for a live player, and, for a logged-in viewer, a salted hash of the user ID (16 hex characters; never the ID, email, or name; none for a viewer who chose Off for their own watch history; the cueflag_mux_viewer_id filter can change or empty it);
* the environment key, when CUEFLAG_MUX_DATA_ENV_KEY is set (it says which Mux Data environment the data belongs to);
* what the Mux Data SDK collects itself: the page URL, the browser and operating system, device, and connection details, playback events (plays, pauses, buffering, errors, quality), a random ID for each view and session, and the viewer's IP address (every beacon carries it, as every web request does).

Cookies stay off unless "Allow Mux Data cookies" is on; only then does Mux set a viewer cookie. Cueflag adds nothing else.

Cueflag prints the Mux Data element inert, and starts it per player only when the player is within 200 px of the viewport or has been played. A player that is far down the page reports nothing until then. A player started by play (it was more than 200 px away, or the browser has no IntersectionObserver) misses the start-up metrics of that view. Activation lasts as long as the player stays in the page: if a script removes the player and puts it back, it starts again from "not near yet".

To make it wait for consent, turn on "Mux Data waits for consent" in Settings, or set mux_data_consent="on" on one player (or "Mux Data waits for consent" in a block). Then it starts only after your consent tool says yes. Cueflag stores no consent: every page load starts as "unknown" (see below), and a player that waits for consent does not start until it is granted.

This contract is stable for 0.x. Send the state any time, in any of three ways; the last signal wins, and repeating one does nothing.

* window.Cueflag.analytics(granted): true grants, false withdraws (a boolean; anything else is ignored). Cueflag creates window.Cueflag if it is missing and keeps any other keys on it.
* A DOM event: document.dispatchEvent(new CustomEvent('cueflag:analytics-consent', { detail: { granted: true } })). Only a real boolean detail.granted counts.
* The WP Consent API (the plugin): when window.wp_has_consent exists, Cueflag asks wp_has_consent('statistics') when its script runs and follows the wp_listen_for_consent_change event for the "statistics" category ('allow' or 'deny'). A true answer at load counts as granted only when a consent type is set (window.wp_consent_type, or the API's window.wp_fallback_consent_type): with none, the API answers true for everything, and a consent tool may set the type a moment later. Cueflag asks again on the wp_consent_type_defined event. A false answer at load means "not yet", not "denied".
* Before Cueflag loads: a page can set window.Cueflag = { analyticsConsent: true } (or false). Cueflag reads that boolean once, as its first signal; anything else is ignored.

What each state does:

* Granted: Mux Data starts in every player that is near or has played.
* Withdrawn (false, or 'deny'): every Mux Data element is removed, which stops monitoring, on every player, whether or not it required consent. Mux Data sends one closing beacon for the view (its end), covering only the time before the withdrawal. A later grant starts it again.
* Unknown (nothing has told Cueflag yet): a player that waits for consent does not start; any other player starts as usual.

Timing: on a normal page Cueflag's script is a deferred module, so it has run before DOMContentLoaded; send signals at DOMContentLoaded or later, or set window.Cueflag.analyticsConsent earlier. On a FluentCommunity portal page the player script loads only once a player appears, but a small loader script wires consent at page load: window.Cueflag.analytics exists, and a signal sent at DOMContentLoaded or later is kept, before any player. A signal sent before the loader runs is lost unless it uses window.Cueflag.analyticsConsent.

The cueflag_mux_data_enabled filter still turns Mux Data off for a player entirely: the element is then not printed at all.

Progress (see "Progress and resume") is separate from Mux Data: it is stored on your own site and in the visitor's browser, and sends nothing to Mux.

## Developer API
Stable for 0.x. Themes and shims call:

    echo cueflag_player( array( 'playback_id' => '…', 'chapters' => array( array( 'time' => '0:00', 'title' => 'Introduction' ) ) ) );

cueflag_player( $args ) is \Cueflag\Render::player( $args ). Arguments (all optional strings unless noted):

* playback_id: a Mux playback ID, a stream.mux.com URL (its ID is used), or an https link to a video that isn't on Mux (see "Other video sources"). Or src: any of those links.
* fields: an array, argument => the custom field (or "post:title" and the like) to read it from: array( 'playback_id' => 'playback_id', 'transcript' => 'transcript_json' ). For playback_id, title, poster, transcript, chapters, captions, signed, autoplay, and loop. With no video from the field or playback_id, the player is an empty string. See "Custom fields and page templates".
* fields_trusted: true (a boolean) in a theme's or plugin's own PHP, where your code and not an author chose the fields. Without it, fields are read with the rights of whoever wrote the content being rendered, and outside any content not at all. Never set it from a shortcode attribute or anything else an author types.
* poster: an image URL. Empty: the Mux or Bunny thumbnail; none for a file or another stream.
* title: the custom title, and Mux Data's video title whatever title_display is.
* title_display: hide, mux, or custom. Empty or anything else: the site setting. custom without a title falls back to mux.
* id: the wrapper's id, reduced to a-z, 0-9, and hyphens and lowercased (link to #intro). Not made unique. Without one: `cueflag-` and the first 8 characters of the playback ID, then -2, -3…, in render order, which isn't always page order.
* chapters: raw rows, each array( 'time' => …, 'title' => … ). time is 0:00, 62:41, 1:02:41 or seconds. title may hold HTML entities, decoded once; tags are stripped. Rows without a usable time or title are dropped; the first chapter at a time wins; rows are sorted. With none, the chapters of a .json transcript, if it has any.
* captions_default, back_to_start, pause_others, resume, sticky, mux_data, mux_data_cookies, mux_data_consent, search, transcript_below: empty or absent means the site setting. Otherwise a bool, an int (0 is off), or on/off, yes/no, 1/0, true/false. Anything else is ignored, except that mux_data and mux_data_cookies can only tighten: on is ignored when the site has it off, and an unrecognised value means off. mux_data_consent goes the other way: only on counts, and an unrecognised value means on. The cueflag_mux_data_enabled filter runs after that, for consent tools: it decides mux_data only, and can turn it on where the settings left it off. It never changes mux_data_cookies.
* transcript: an https URL to a .json or .vtt file, a media library ID (an int or a string), or "captions". It is what search searches, and what the transcript under the player shows. A source that isn't one of these is ignored, and editors get a note.
* captions: a captions file (a .vtt URL or a media ID), tried before the video's own captions. It is not the on-at-start flag: that is captions_default.
* transcript_load: open, visible, or eager. Empty or anything else: the site setting. The transcript under a player, when it is built from captions, loads eager only once Cueflag has the captions cached; until then it loads when opened (or, with transcript_collapsed off, when scrolled into view). So a player never fetches the video's own captions while the page renders. A captions file set on the player is offered even when the video has no captions provider or its own captions are known to be none, and then never loads eager. Once the video's own captions are cached, an eager transcript reads the captions file as the page renders, which can take up to 5 seconds when the file isn't cached yet. (A [cueflag_transcript] can: see its load attribute.)
* transcript_collapsed: false (or no, off, 0) starts an eager transcript open.
* signed: true, on, yes, 1, or any word that isn't clearly off, for a Mux playback ID with a signed policy. Only turns signing on. See "Signed playback".
* mode: live for a live stream. Anything else is on demand. Cueflag never switches it.
* autoplay, loop: on, true, yes, or 1. Anything else is off. See "Autoplay and Loop".
* scope (PHP only): "<name>:<id>" for something an integration owns (FluentCommunity's is fc_lesson:<id>). A scoped player needs that integration's literal true from cueflag_can_view. Authors can't set it: the shortcode and block never pass it.
* post_id (an int): the post the player belongs to. Without it, the current post.
* gated (a bool): true when a gate encloses the player that isn't a shortcode Cueflag can see, such as a template that checks membership. For a visitor, a gated player's search and transcript expire after 3 hours; either way the render defines DONOTCACHEPAGE.

The shortcode and the block can't set post_id, gated, or scope.

It returns final, escaped HTML. Print it as is: don't run it through wpautop or kses. It returns:

* '' inside wp_head (SEO plugins run shortcodes there);
* in a feed, the poster linked to the post, or a "Watch the video" link;
* for media that doesn't resolve, an error for users who can edit posts, and a "This video is unavailable." box for visitors;
* for a viewer cueflag_can_view refuses, a "This video isn’t available to you." box (cueflag_denied_message). For a signed video that is the poster (when it isn't a Mux image) or a plain box, and no token is made;
* for a signed video with no signing key, or one whose tokens can't be made, "This video is unavailable." (editors see why), never the unsigned address;
* when the plugin's built files are missing, the "unavailable" box for visitors, and for editors an error saying to reinstall from the release zip;
* otherwise the player, then the transcript under it. Users who can edit the post get a note before it for a bad transcript source.

A transcript on its own: echo \Cueflag\Render::transcript( $args ). It takes the [cueflag_transcript] attributes (signed included: a signed video's transcript with no playback_id needs it), plus post_id, gated, and scope as above, and returns '' in wp_head, in feeds, for a viewer cueflag_can_view refuses, and for an eager source that can't be read. Editors get a note for a bad source.

A [cueflag_time] from PHP: register a shortcode to \Cueflag\Shortcodes::time, as for [pptime] above.

### Events and markup
* cueflag:ended: a CustomEvent fired on <cueflag-controller>, bubbling and composed, when a player's video reaches its end. event.detail.media is the player's media key (mux:<playback ID>, bunny:<pull zone>/<video ID>, or file: and 32 characters of a hash of the address), or '' for a player with none. Cueflag's own FluentCommunity script listens for it; so can yours.
* cueflag:progress: a CustomEvent on the media element, bubbling and composed, after each answer from the progress route (and when a save failed): event.detail has media, ok, and, for an answer, watched and duration in seconds; a failure that has stopped saving for the page also has final: true. Cueflag's FluentCommunity script listens for it. It only moves a note: the server decides completion.
* data-cueflag-media on the player's wrapper (the .cueflag element): the same media key.
* data-cueflag-sticky on the wrapper while the sticky mini player is on for that player (an integration may remove it to switch sticky off for that player), and data-cueflag-stuck while it is stuck (for styling; don't set it).

### Filters
* cueflag_resolve_media( array $args ): the player's arguments, before the video is resolved. Return them with fields filled in: playback_id, src, poster, title, transcript, captions (from post fields, say). The block passes every field but src, empty when not set; the shortcode passes every field except captions, which it leaves out unless it names a file. So treat a missing field and '' alike: fill a field when it is empty, not only when it is missing. It runs on every player render, and for [cueflag_transcript] with only playback_id.
* cueflag_field_allowed( bool $allowed, string $name, int $post_id, string $argument ): whether a player may read this custom field. It can only refuse: only true allows, and the fields Cueflag never reads are refused before it runs. $argument is what the field would fill: playback_id, title, poster, transcript, chapters, captions, or signed.
* cueflag_field_value( mixed $value, string $name, int $post_id, string $argument ): a custom field's value, for a field plugin that doesn't keep it as plain post meta. Return what you would type (an ID, a URL, text), or for chapters an array of rows with time and title.
* cueflag_can_view( bool $allowed, \Cueflag\Resource $resource, int $user_id, string $purpose ): whether this viewer may see this video or transcript. $purpose is render (before a player or transcript is printed), playback (before tokens are made, at render and on every refresh), transcript (before a transcript's words or chapters go out, in the page or from the REST route), cues (on every search request) or progress (before a member's position and watched seconds are read or saved; an integration that allows a scoped resource for playback should allow it for progress too, or members' progress isn't saved). Signed media ($resource->signed) starts at true, as public media does (since 0.7.0; it used to start at false): refuse it here to keep it to members. Scoped resources ($resource->scope, such as fc_lesson:12) start at false and need a literal true: with no integration they fail closed. Answer only for what you own (your scope prefix, the signed media you sell) and return $allowed unchanged for the rest: a bare true for "any member" would open every lesson scope to every member, and undo another callback's refusal of a signed video. Refusing is always safe, and the last callback's answer stands, so to narrow another integration's yes, refuse at a later priority. The cues answer carries the words too: the transcript file's text, or the captions'. To keep a transcript's words private, refuse both transcript and cues. Only a literal true allows: false, null, 1, or a WP_Error refuses. On a post it runs only after WordPress allows: the post exists, isn't password-protected, and is published or readable by this logged-in viewer. The filter can refuse, but can't open what WordPress refuses. With no post ($resource->post_id 0, a render outside any post) WordPress checks nothing, and the filter's answer alone decides, from the same start: true for signed and public media, false for a scope. $resource has post_id, media (`mux:` and the playback ID), transcript and captions (as source descriptors: `captions`, `a:` and a media ID, or `u:` and a URL), gated, signed, scope, and live. $user_id is 0 for a visitor, a membership bypass link included. A visitor's ungated page can be page-cached, so the first visitor's answer is served to the next: if your answer for a visitor varies per request, call \Cueflag\Access::no_page_cache() (it defines DONOTCACHEPAGE) when you answer.
* cueflag_signed_source_allowed( bool $allowed, int[] $posts, \Cueflag\Resource $resource, string $printed_by ): whether a signed video may play in a player written in these posts. Asked while a post's content or a block theme's template renders, of blocks and shortcodes, for signed videos, and for one that Mux hasn't answered about yet when it isn't in the post itself. $posts holds the post, and any synced pattern or card the player is in; 0 means text of unknown origin. It starts at whether every one's author has the minimum role, so at false with a 0. $printed_by is the shortcode or block that prints the player; php for other code in the content's filters, such as a page builder's; and empty for text that may be anyone's, a comment's too. Answer true only for a $printed_by where nobody but people you trust can write. cueflag_can_view still decides after it.
* cueflag_video_details( array $details, \Cueflag\Media $media, int $post_id ): what search engines are told about a public video, printed with its player, as schema.org VideoObject properties (name, thumbnailUrl, uploadDate, contentUrl, or embedUrl, description, duration, hasPart). Return them changed, or false for none.
* cueflag_denied_message( string $message, \Cueflag\Resource $resource, int $user_id ): what a refused viewer sees in place of the video. Plain text: it is escaped. Empty or not text: the default.
* cueflag_signer( ?\Cueflag\Mux\Signer $signer ): the Mux signer. Return a \Cueflag\Mux\Signer for a key kept somewhere other than wp-config.php. Add it before init.
* cueflag_bunny_signer( ?\Cueflag\Bunny\Signer $signer ) and cueflag_bunny_credentials( ?\Cueflag\Bunny\Credentials $credentials ): the same for Bunny's token key and API key, kept somewhere other than wp-config.php. Return a \Cueflag\Bunny\Signer( $token_key ) or a \Cueflag\Bunny\Credentials( $library_id, $api_key ). Anything else is ignored.
* cueflag_can_browse_bunny( bool $allowed, int $user_id ): whether this user may list the Bunny library. Starts at the answer for Mux's (cueflag_can_browse_mux); only a literal true allows, and never for someone who can't edit posts. Uploads to Bunny ask cueflag_can_upload_mux_video, as uploads to Mux do.
* cueflag_token_ttl( int $ttl, \Cueflag\Resource $resource, int $user_id ): how long a signed video's tokens last, in seconds. Default 4 hours on demand, 6 hours live; the answer is kept between 300 and 86400. Not a number: the default.
* cueflag_render_scope( string $scope, array $args ): the scope a render belongs to, for an integration that owns something WordPress doesn't (FluentCommunity's lesson). Answer only while rendering what you own; anything not shaped <name>:<id> counts as none.
* cueflag_ref_ttl( int $ttl, \Cueflag\Resource $resource, int $user_id ): how long, in seconds, a page's search and transcript keep working, and a signed player's token refreshes. It can only shorten. The defaults: 12 hours for a logged-in viewer, 3 hours for a visitor on a gated render, 12 hours for a visitor's signed video (on a post or not; since 0.7.0), 7 days for a visitor outside any post, and no limit for a visitor's unsigned video on an ungated post (until the post is edited). 0 or a longer answer keeps the default; a visitor's unsigned video on an ungated post takes any positive answer. A reference minted before Cueflag knew a video was signed, that would outlive a signed one, gets 410 once the Mux cache says signed, and the player, search, and transcript ask for a reload (a Reload button, or a note to reload); the reloaded page has a signed reference. A page cache holds such references in every page it cached before the Mux API was set up (or before it learned the video is signed), and serves the same 410 to every visit until purged: purge the page cache after setting up the Mux API.
* cueflag_transparent_shortcodes( array $tags ): shortcodes that lay content out, or call Cueflag, and never gate it. Every other shortcode around a player counts as a gate: a shorter-lived reference, and the render defines DONOTCACHEPAGE. A shim whose own shortcode calls Render::player() must list that shortcode here. Default: WordPress's caption, wp_caption, gallery, embed, audio, video, and playlist.
* cueflag_timestamp_tags( array $tags ): shortcode names handled as timestamps, as [pptime] above. Letters, digits, "_", and "-". cueflag_time is always one; Cueflag's other tags can't be.
* cueflag_caption_providers( array $providers ): where captions come from, tried in order: the first whose handles() accepts the media key answers. It receives and must return provider instances, such as array( new \Cueflag\Captions\MuxHls(), new \Cueflag\Captions\BunnyStream() ), the default; class names are dropped. Each implements \Cueflag\Captions\Provider: name(), handles( $media_key ), and cues( $media_key, $locale ), which returns status (ok, none, or error), language, and cues as array( start, end, text ) rows (see the interface). A provider that can read a signed video's captions also implements \Cueflag\Captions\SignedProvider: signed_cues( $media_key, $locale ). It must use any token it makes at once and never return, cache, or log it.
* cueflag_fetch_parallel( bool $parallel ): false fetches a video's caption segments one at a time. Much slower: about 7.6 seconds against 0.19 for an 83-minute video. It is one at a time anyway without cURL, behind a WordPress proxy, or with WP_HTTP_BLOCK_EXTERNAL.
* cueflag_private_upload_dirs( array $dirs ): folders under uploads, relative to it, that Cueflag never reads. Default: woocommerce_uploads, edd.
* cueflag_upload_is_private( bool $private, string $real_path ): the last word on a file under uploads. Return false to read a file Cueflag's checks refused (a folder whose .htaccess only blocks hotlinking, say, or one of the rules in "Compatibility"), or true to refuse one they allowed (a folder nginx denies).
* cueflag_mux_data_enabled( bool $enabled, \Cueflag\Media $media, array $args ): whether this player reports to Mux Data, after the settings and the player's own value. For a consent tool: it can turn Mux Data on or off. It never changes cookies.
* cueflag_mux_viewer_id( string $viewer_id, int $user_id ): the viewer id sent to Mux Data for a logged-in viewer: 16 hex characters of a salted hash of the user ID. '' sends none.
* cueflag_mux_credentials( ?\Cueflag\Mux\Credentials $credentials ): the Mux API token. It gets the one from the wp-config.php constants (or null) and may return a \Cueflag\Mux\Credentials for a token kept elsewhere. Anything else is ignored. See "Mux API and the picker".
* cueflag_can_browse_mux( bool $allowed, int $user_id ): whether this user may list the Mux library in the block editor. Starts at current_user_can( 'edit_others_posts' ); only a literal true allows, and never for someone who can't edit posts. Looking up a typed ID needs only edit_posts.
* cueflag_can_edit_mux_captions( bool $allowed, int $user_id, int $post_id ): whether this user may add and delete caption tracks on Mux videos from the block editor. Starts at current_user_can( 'edit_others_posts' ); only a literal true allows, and never for someone who can't upload files or edit the post. $post_id is 0 when the editor only asks whether to show the buttons. The check is not tied to the video: a user it allows can change captions on any video in the token's Mux environment. Tracks are deleted at Mux for every site that plays the video. See "Captions from the block editor".
* cueflag_can_upload_mux_video( bool $allowed, int $user_id, int $post_id, int $lesson_id ): whether this user may upload a video to Mux from the block editor. Starts at current_user_can( 'edit_others_posts' ); only a literal true allows, and never for someone who can't upload files, or who can't edit the post (or manage the FluentCommunity lesson's course). $post_id is the post being edited, $lesson_id the lesson, one of them each time; both are 0 when the editor only asks whether to show the button. The check is not tied to a video: a user it allows may upload any number of videos to the token's Mux environment. See "Uploading video from the block editor".
* cueflag_progress_mux_duration( ?int $duration_ds, string $media_key, \Cueflag\Resource $resource ): the video's length as Mux knows it, in tenths of a second, for a progress write. null, or an int outside 1 second to 12 hours, means unknown. Answer from a cache, never with a request to Mux; Cueflag's own answer comes from its Mux API cache.
* cueflag_progress_required( bool $required, \Cueflag\Resource $resource, array $args ): true keeps a member's progress syncing to the server for this player even with Resume off (no seek, no note). Asked only for a logged-in viewer's on-demand video with the progress table ready, and only true counts. FluentCommunity answers true for a seconds-mode lesson's required video.

### Options and constants
* cueflag_ref_rotation (an option, a number, 1 by default): raising it invalidates every reference at once. On every open page, search and transcripts that haven't loaded yet then say "This page is out of date. Reload it…", and cached pages do the same until the cache refreshes. Setting it back to an earlier value (deleting it means 1) revives references sealed under that value; rotate the auth salt to retire them for good.
* CUEFLAG_MUX_DATA_ENV_KEY (a constant in wp-config.php): sends Mux Data to that environment.
* CUEFLAG_MUX_TOKEN_ID and CUEFLAG_MUX_TOKEN_SECRET (constants in wp-config.php): a Mux API token (Read is enough for the picker; Read and Write for captions and uploads). See "Mux API and the picker".
* CUEFLAG_BUNNY_TOKEN_KEY and CUEFLAG_BUNNY_API_KEY (constants in wp-config.php): a Bunny Stream library's token authentication key and API key. See "Bunny Stream: private videos, library, and uploads".
* cueflag_db_version (an option): the progress table's schema version (2).
* DONOTCACHEPAGE: Cueflag defines it for a gated render, a render to a logged-in viewer, a page with an editors' note, a signed player, or transcript (allowed or refused: the answer is this viewer's), an eager transcript whose source is busy or failing for now (a cached page would keep the gap), and every response on cueflag/v1. Caching plugins (LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache) honour it. A server or CDN cache that ignores it (Varnish, an nginx fastcgi_cache, a host's cache, Cloudflare APO) must bypass gated and signed pages itself.

The block editor fills the Chapters box from GET /wp-json/cueflag/v1/transcript-chapters/{id}, where id is a media library ID. It needs edit_posts and a file the user can open (read_post), and answers { chapters, count }: the lines and how many. A file that reads but has no chapters answers '' and 0. Errors: 401 cueflag_login (not logged in), 403 cueflag_forbidden (no edit_posts), and 404 cueflag_no_file for any file that can't be read (missing, not a transcript, private, trashed, unreadable, or too large). Like every cueflag/v1 route, it is private, no-store, and noindex.

Search and transcripts load from /wp-json/cueflag/v1/cues/{ref} and /wp-json/cueflag/v1/transcript/{ref}. A reference is sealed with a key derived from the site's auth salt, so it can't be read or altered, and it names the post, the video, and the sources. The routes take nothing else. Every request checks the viewer again (cueflag_can_view). Responses are private, no-store. Limit these routes per IP at your firewall if you need to. The sealed reference now also carries whether the video is signed or live and its scope; one made by 0.2.0 or 0.3.0 on a post still opens. One made outside any post (a FluentCommunity lesson, or a player outside the loop on a page that isn't a single post: a widget, a theme template) gets 410 once, and asks for a reload, which brings a new one.

The token route, GET /wp-json/cueflag/v1/token/{ref}, answers { video, thumbnail, storyboard, exp, ttl } for a signed video's reference, after the whole access policy has run again for this viewer: the three tokens (storyboard is '' for live; for a private Bunny video only video is set, one token for everything), the expiry as Unix time, and the lifetime in seconds. Errors: 404 cueflag_not_signed (the reference isn't for signed media), 500 cueflag_no_signer (no signing key, or signing failed), and the access errors the other routes give (410 cueflag_bad_ref, cueflag_expired, and cueflag_stale; 401 cueflag_login; 403 cueflag_wrong_user and cueflag_denied). It never answers with an unsigned address. Each call makes three RSA signatures: limit it at your firewall. Every response on cueflag/v1, errors included, is private, no-store, noindex, and defines DONOTCACHEPAGE, so a page cache that caches REST answers (LiteSpeed Cache) leaves them alone.

The progress route is described in "Progress and resume", the picker's two routes in "Mux API and the picker", the three caption routes in "Captions from the block editor" and the three upload routes in "Uploading video from the block editor"; they are on cueflag/v1 as well, so every answer is private, no-store, and noindex, with DONOTCACHEPAGE.

With FluentCommunity active, POST /wp-json/cueflag/v1/fc/ended records that the logged-in student reached the end of a lesson's required video. It takes course, lesson (both IDs) and media (a media key, as in the player's data-cueflag-media), and nothing else: the user, the lesson's body, enrollment, and access come from the server, and the media must be that lesson's required video. It answers { "watched": bool, "auto": bool }. Errors, with a fixed message each: 401 without a logged-in session and nonce; 403 cueflag_fc_not_enrolled (not enrolled) or cueflag_fc_locked (a lesson the student can't open yet); 404 cueflag_fc_not_found (no such published course or lesson) or cueflag_fc_not_counted (the video doesn't count toward this lesson); 409 cueflag_fc_not_enough, in seconds mode only, with { watched, needed } in seconds (the lesson's measure hasn't been reached); 500 cueflag_fc_error. In seconds mode a request is answered from the student's progress row, not from "the video ended". WordPress itself answers 400 rest_invalid_param for a missing or invalid argument. It is on cueflag/v1, so it is private, no-store, and noindex like the others, with the same CORS and JSONP handling, and can't be batched.

## Troubleshooting
* Search says "Search isn't available for this video", or there's no transcript: the video has no captions (Mux's auto-captions can take a while; Cueflag checks again after 6 hours), or its transcript file can't be read. With WP_DEBUG on, editors get an HTML comment naming a transcript source that failed while the page rendered (an eager transcript, or chapters read from a .json), and why.
* Search and transcripts never load, and the browser console says "Cueflag: search could not load" or "the transcript could not load": check that /wp-json/ answers on this site's own address. If it redirects (to another host, to https, or to add a slash), they break: Cueflag never follows a redirect.
* A rest_url filter that points REST at another host isn't followed: Cueflag asks this site's own host, at the same path.
* "This page is out of date. Reload it…": the post was edited, the auth salt, or cueflag_ref_rotation changed, or the page's reference expired. A page cache that keeps an old copy past an edit shows this until it refreshes.
* "Log in again…": a logged-in viewer's session ended. Their search and transcript don't work for anyone else.
* Every player behind a shim counts as gated (3-hour references for visitors, and DONOTCACHEPAGE): list the shim's shortcodes in cueflag_transparent_shortcodes.
* A file in the media library is refused: see "Uploads" above.
* "Session expired. Reload the page to keep watching.": a signed video's tokens ran out and couldn't be renewed (a closed laptop, a lost connection, or a viewer whose access ended). Reload. If it happens early on every page, check cueflag_token_ttl and the server's clock.
* A video that isn't on Mux doesn't play: an .m3u8 stream's host sends no CORS headers (the browser console says so), the host allows only some domains, a Bunny library asks for tokens, and Cueflag has no key for it (press Check in Settings → Cueflag → Other sources), or the file is in a format this browser can't play (.mov often is). Open the address itself in a new tab: if it doesn't play there, Cueflag can't play it.
* Editors see "this Bunny link doesn't name its pull zone": add the zone in Settings → Cueflag → Other sources, or paste the video's HLS playlist URL.
* There is no Bunny library or upload in the block: the library ID, pull zone, or CUEFLAG_BUNNY_API_KEY is missing (the settings tab says which), the key can only read (uploads), or the user may not browse or upload (cueflag_can_browse_bunny, cueflag_can_upload_mux_video).
* A signed video doesn't play, or shows "This video is unavailable.": the signing key isn't set up (Settings → Cueflag says so), the signing key was deleted in Mux, or, without the Mux API set up, the playback ID is a public one marked signed. A signed ID that isn't marked signed gets no token and Mux refuses it.
* A signed video shows "This video isn't available to you.": the post's author is below "Minimum role for signed videos" in Settings → Cueflag → Mux and uploads (Editor unless changed; people who can edit the post see a note that says so), the player was printed by something other than the post itself (a comment, a page builder; see "Whose posts"), a cueflag_can_view callback refused this viewer (a membership plugin, say), or, in a FluentCommunity lesson, FluentCommunity doesn't let them open it. Until 0.7.0 a signed video played for nobody without a callback; it now plays for everyone who can see the page, in posts by authors with that role.
* Uploaded transcripts are "private" but are public: see "Compatibility".
* A video doesn't resume: Resume is off for the site or the player; the saved position was under 5 seconds or past 95%; the viewer used the slider, search, or a chapter before pressing play; a visitor's browser blocks or clears its storage; Members' progress also needs its table: "Progress isn't being saved on this site right now" (503 cueflag_progress_off) means it isn't there. Cueflag creates it on the first request after an update and tries again an hour after a failure, so check that the database user may create tables.
* A lesson in seconds mode doesn't unlock: the student hasn't been credited enough (the credit is capped at about real time, 3 seconds per second at 3×), the progress route is blocked by a firewall or an ad blocker (the note says "Your progress couldn't be saved yet"), or the video is longer than Cueflag thinks (without the Mux API its length is the viewer's browser's first report). Lower the threshold, or turn off the requirement, in Settings → Cueflag → Lessons.
* "Browse Mux library" isn't there: the Mux API isn't set up (see Settings → Cueflag → Mux and uploads), the user may not browse it (cueflag_can_browse_mux), or the editor has no wp.apiFetch. "The Mux API token was refused." means the token was revoked or is for another environment.
* The Captions panel has no Add button, or says Cueflag couldn't tell whether the token can add captions (an "unknown" answer hides Add and Delete too): try "Check again" in a few minutes. Or the token is Read only (see Settings → Cueflag → Mux and uploads, then "Check again" after replacing it), the user may not edit captions (cueflag_can_edit_mux_captions), or the video is a live stream or not ready on Mux.
* The "Upload a video to Mux" button isn't there: the block already has a video, the Mux API isn't set up, or its token is Read only (see Settings → Cueflag → Mux and uploads, then "Check again"), the user may not upload (cueflag_can_upload_mux_video, upload_files, editing the post, or FluentCommunity's rights on the lesson), or FluentCommunity's editor was opened without a lesson.
* An upload fails with "The upload failed. Please check your connection and try again.": the connection dropped for good, or a Content Security Policy, firewall, or ad blocker stopped the browser reaching Mux's upload address (see "Uploading video from the block editor").
* "Mux can't download files from this site": the site isn't reachable from the internet over https at a public IPv4 address, or its name is a local one (a Local site, .lcl, .test, a LAN host). Captions can be added only from a site Mux can reach. A site whose own name resolves to a private address on its own server (split-horizon DNS, an /etc/hosts entry, Docker) is treated as unreachable too, even if the public internet can reach it.
* A track added from WordPress stays Processing, or shows Failed: Mux couldn't download the file, usually because a login wall, firewall, or IP allow list blocked it. The panel says so when Mux does. To see whether a firewall refuses Mux by its name, run curl -I -A "curl/7.43.0 (Mux)" with the file's address: 200 is fine, 403 is the firewall. Delete the track and add the file again once Mux can reach it.
* A signed video is marked nowhere and doesn't play on the first view after it was added: signed detection needs a lookup that runs in the background (WP-Cron). Load the page again, or tick "Signed playback" by hand.
* "Cueflag: a reference could not be minted" in the PHP error log, and an editors' note on the player: it plays, but has no search, and its transcript shows only if it loads eager. Usually a transcript or captions link too long to seal: use a shorter link or a media ID.

## Credits
* @mux/upchunk (MIT), which sends an upload to Mux in chunks, and its dependencies xhr, event-target-shim, and xhr's small dependencies is-function, parse-headers, xtend, and global (all MIT). They are built into Cueflag's upload script (cueflag-upload.js), which loads only while a video is uploading.
* tus-js-client (MIT), which sends an upload to Bunny, and its dependencies js-base64, url-parse, querystringify, and requires-port (all MIT, but js-base64, which is BSD-3-Clause). They are built into cueflag-upload-tus.js, which loads only while a video is uploading to Bunny.
