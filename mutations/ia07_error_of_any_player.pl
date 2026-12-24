# IA07_ERROR_OF_ANY_PLAYER: The error of an interaction's own player covers the video.
BEGIN {
    $from = q~if (!isMainPlayerEvent(e) && e.target !== document) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
