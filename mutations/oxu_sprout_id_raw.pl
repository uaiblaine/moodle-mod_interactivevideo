# OXU_SPROUT_ID_RAW: SproutVideo's fallback address takes the author's id unencoded.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~videoId.split('/').map(encodeURIComponent).join('/')~;
    $to = q~videoId~;
}
s/\Q$from\E/$to/;
