# MLM_VIDEOTRACK_IGNORED: the tracks of a video track interaction are not among the module's videos.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($item->type !== self::VIDEOTRACK_TYPE || empty($item->content)) {~;
    $to = q~            if (true) {~;
}
s/\Q$from\E/$to/;
