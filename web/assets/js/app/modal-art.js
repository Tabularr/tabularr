/**
 * The art header of a dialog about one title, which partials/modal-art-header.php writes. A
 * poster the server was too busy to send is asked for again by app/picture-retry, and one the
 * artwork proxy could not serve after the last try is hidden, so its frame shows the glyph under
 * it rather than a broken image and keeps the header's height and the name's place. Its backdrop is loaded by the probe app/detail-panel answers for.
 */
import {registerActions} from "app/actions";
import {askPictureAgain} from "app/picture-retry";

registerActions({
    "modal-art.poster-fallback": (element) => {
        if (element instanceof HTMLImageElement && askPictureAgain(element)) {
            return;
        }
        element.hidden = true;
    },
});
