# S328_poster_always_animated.
BEGIN {
    $from = q~$answer->animated = is_array($options) && !empty($options['animatedposter'])~;
    $to = q~$answer->animated = true~;
}
s/\Q$from\E/$to/;
