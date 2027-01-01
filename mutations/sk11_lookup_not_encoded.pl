# SK11_lookup_not_encoded: The Wistia lookup sends the dropped address unencoded.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'https://fast.wistia.com/oembed?url=' . rawurlencode($video->videourl)~;
    $to = q~'https://fast.wistia.com/oembed?url=' . $video->videourl~;
}
s/\Q$from\E/$to/;
