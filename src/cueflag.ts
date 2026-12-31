import '@videojs/html/video/player';
// Live mode (mode="live"): the live player and its "LIVE" button. The media is the same <mux-video>.
import '@videojs/html/live-video/player';
import '@videojs/html/ui/live-button';
// Pinned to hls.js: the default entry is moving to SPF, which reports less to Mux Data.
import '@videojs/html/media/mux-video/hls-js';
// HLS that isn't on Mux (Bunny Stream, any .m3u8): the same hls.js. A video file is a plain <video>.
import '@videojs/html/media/hlsjs-video';
import '@videojs/html/extensions/mux-data';
import '@/components/videojs/video/skin';
// The neutral skin has no seek buttons; Cueflag's template adds ±10 s ones.
// Registered here, not in the vendored skin.ts, which stays as shipped.
import '@videojs/html/ui/seek-button';
// Cueflag's chapter menu is a plain radio group; the skin only uses generated ones.
import '@videojs/html/ui/menu-radio-group';
// Search matches on the time slider (skin edit 9).
import '@videojs/html/ui/time-slider-markers';
import { registerIcons } from '@videojs/html/icons';
import { seekIcon } from '@videojs/html/icons/neutral';
import './cueflag.css';

registerIcons('neutral', { seek: seekIcon });
import { pageConsent } from './elements/analytics';
import './elements/cueflag-controller';
import './elements/cueflag-chapters';
import './elements/cueflag-search';
import './elements/cueflag-transcript';
import './elements/cueflag-time';
import './elements/cueflag-playlist'; // last: it shows and plays the players above

// The consent signals (window.Cueflag.analytics, the event, the WP Consent API) are wired once per page.
pageConsent();
