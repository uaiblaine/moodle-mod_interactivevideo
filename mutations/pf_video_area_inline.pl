# PF_VIDEO_AREA_INLINE: any file of the video area is rendered by the browser.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $filearea === 'video' && !preg_match(~;
    $to = q~return false && !preg_match(~;
}
s/\Q$from\E/$to/;
