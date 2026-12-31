import { createPlayer } from '@videojs/html';
import { videoFeatures } from '@videojs/html/video';

/**
 * A `PlayerController` typed for the video preset's store.
 *
 * At runtime this is what `@videojs/html/video` exports: the preset builds its
 * own the same way, on the same shared `playerContext`, so it finds the store
 * of the enclosing `<video-player>`. We build it here only for the types: the
 * preset's own declaration leaves the store's state `unknown`, and selectors
 * then fail to type-check. Still so in 10.10.0; revisit on upgrade.
 */
export const { PlayerController } = createPlayer({ features: videoFeatures });
