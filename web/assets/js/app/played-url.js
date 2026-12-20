/**
 * The address a media element plays a file from, with no conversion.
 *
 * `play=1` tells the server that the player asks for the next part by itself, so on Windows it sends
 * the file in parts and holds it open for none of the time between them. `App\Web\Http\PlayedFile`
 * has the reason. A download link of the same file goes without it.
 *
 * @param {string} serveUrl
 * @returns {string}
 */
export function playedUrl(serveUrl) {
    return serveUrl + (serveUrl.includes("?") ? "&" : "?") + "play=1";
}
