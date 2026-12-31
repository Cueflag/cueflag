/**
 * The player element Cueflag's elements live in: `<video-player>` on demand, `<live-video-player>`
 * for a live stream (mode="live"). One selector, so a controller or search box finds either.
 */
export const PLAYER = 'video-player, live-video-player';

/**
 * A player's media element: `<mux-video>`, `<hlsjs-video>` for HLS that isn't on Mux, a plain
 * `<video>` for a file, or `<youtube-video>` or `<vimeo-video>` (Render::media_element()).
 */
export const MEDIA = 'mux-video, hlsjs-video, video, youtube-video, vimeo-video';
