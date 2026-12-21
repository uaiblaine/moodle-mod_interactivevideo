# VS49_stored_video_unclaimed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return registry::claimed($videourl);~;
    $to = q~        return true;~;
}
s/\Q$from\E/$to/;
