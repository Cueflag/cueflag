=== Cueflag ===
Contributors: blaine-moore
Tags: video, mux, transcript, chapters, captions
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0-rc.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

A video player for lessons, talks, and webinars: chapters, search inside the video, and a transcript that follows along.

== Description ==

Cueflag plays your videos in a modern player (Video.js 10) made for long videos that people come back to.

* **Search in the video.** Viewers type a word and jump to where it was said.
* **A transcript under the player** that follows along. Click a line to go to it. Drag its corner to make it taller.
* **Chapters** on the timeline and in a menu, and time stamps in your text that move the video.
* **Resume.** Viewers carry on where they stopped; signed-in members do so on any device.
* **Playlists**, a mini player that stays in view while reading, speeds up to 3x, and muted autoplay for a page's header.
* **Private videos** with Mux's signed playback or a private Bunny library: links that end after a few hours and renew while the video plays.
* **Uploads from the block editor** to Mux or Bunny, with captions.

It plays videos from Mux (including live streams), Bunny Stream, YouTube, and Vimeo, and from the address of an .mp4, .webm, or .m3u8 file. Bunny support is experimental: it is built from Bunny's documentation and hasn't been used with many real libraries yet. Please report what doesn't work.

Add a player with the "Cueflag Player" block, or a shortcode:

`[cueflag playback_id="…" title="Welcome" /]`

It also works in page templates, with values from custom fields (Advanced Custom Fields included), in FluentCommunity lessons, which can wait for the video to be watched, and shows a member's videos in FluentCRM. It can convert Presto Player blocks, one at a time, when you ask.

There is no paid version. The full manual is in the plugin's folder, as docs/manual.md.

== Installation ==

1. Install and activate the plugin.
2. Add a "Cueflag Player" block to a page, and paste a Mux playback ID or a link to a video.
3. Look through Settings → Cueflag. Everything there is optional.

Public videos need no key. Browsing your Mux or Bunny library, uploading, and private videos do: Settings → Cueflag says where to find each one. Keys can go in wp-config.php (recommended) or be saved, encrypted, on that page.

== Frequently Asked Questions ==

= Do I need a Mux account? =

No. Mux is one of the places a video can be. A link to a video file, or to a video on Bunny Stream, YouTube, or Vimeo, works too.

= Where does the transcript come from? =

From the video's captions. You can also give a player a transcript file of its own (.vtt, .srt, or .json). YouTube and Vimeo don't share their captions, so videos there need a file.

= Can members-only videos stay private? =

Yes, with signed playback at Mux, or a private Bunny Stream library. Cueflag plays such a video only in a post by an Editor or Administrator (you can lower the role), and for whoever may see that page, so protect the page with your membership plugin. YouTube videos, Vimeo videos, and plain files can't be made private this way.

= What does it save about my viewers? =

Where they stopped and which parts they watched. For visitors, that stays in their browser. For signed-in members it is also in your site's database. You can turn that off for the site or for one person, members can turn it off themselves, old records can expire, and WordPress's export and erase tools include them. Settings → Privacy → Policy Guide has a suggested text.

= Why does a YouTube video look different? =

YouTube allows nothing on top of its player, so it keeps its own controls. The chapters and the transcript are under it.

== External services ==

Cueflag shows videos kept at other companies. Which of these it contacts depends only on the videos you add and the keys you set up. Each receives the visitor's IP address and browser details, as any website does.

**Mux** (videos, pictures, captions, live streams, uploads). When a page has a Mux video, the visitor's browser loads the picture, captions, and video from Mux (mux.com), and your server gets the video's captions from there for the transcript and search. With a Mux API token, your server asks Mux about your videos, and the block editor can send it a video file that you choose. [Terms](https://www.mux.com/terms), [privacy](https://www.mux.com/privacy).

**Mux Data** (viewing statistics, off unless you turn it on). While a Mux video plays, the visitor's browser sends Mux (litix.io) the page's address, the video, what the player does, and a random or anonymous viewer ID. A setting makes it wait for the visitor's consent. Same terms as Mux.

**Bunny Stream** (videos, pictures, captions, uploads). The visitor's browser loads the video from your Bunny library (b-cdn.net). With an API key, your server asks Bunny (video.bunnycdn.com) about your videos, and the block editor can send it a video file that you choose. [Terms](https://bunny.net/tos/), [privacy](https://bunny.net/privacy/).

**YouTube.** The picture may load from i.ytimg.com before the video is played (a setting turns that off). YouTube's own player loads, from youtube-nocookie.com and youtube.com, when the visitor presses play. Your server asks YouTube for the video's title, picture, and length. [Terms](https://www.youtube.com/t/terms), [privacy](https://policies.google.com/privacy).

**Vimeo.** The same: the picture from i.vimeocdn.com, then Vimeo's player from player.vimeo.com, with its "do not track" setting, when the visitor presses play. Your server asks vimeo.com about the video. [Terms](https://vimeo.com/terms), [privacy](https://vimeo.com/privacy).

A link to a video, captions, or transcript file at any other address is loaded from there.

== Source code ==

The scripts in assets/build are made from readable source, in the src folder of the plugin's public repository, with the steps to build them: https://github.com/cueflag/cueflag

The libraries inside them, and their licenses, are listed in third-party-licenses.txt.

== Changelog ==

= 1.0.0 =
* First public release.

== Upgrade Notice ==

= 1.0.0 =
First public release.
