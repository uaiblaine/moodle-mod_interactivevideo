# VS41_session_any_video.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|| !self::stores_video($activity->videourl, $stored)~;
    $to = q~~;
}
s/\Q$from\E/$to/;
