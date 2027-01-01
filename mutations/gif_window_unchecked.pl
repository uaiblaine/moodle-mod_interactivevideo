# GIF_window_unchecked: the window write takes any start and end PARAM_FLOAT lets through.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!self::video_window_is_storable($start, $end)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
