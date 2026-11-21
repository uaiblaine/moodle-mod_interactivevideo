# OXS_RUTUBE_ID_UNCHECKED: Rutube's player takes any video id from the author's link.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!VIDEO_ID.test(videoId)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
