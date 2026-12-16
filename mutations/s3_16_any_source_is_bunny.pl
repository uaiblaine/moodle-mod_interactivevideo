# S316_any_source_is_bunny.
BEGIN {
    $from = q~return isset(videosource\dispatch::sources()[self::SOURCE]);~;
    $to = q~return (bool) videosource\dispatch::sources();~;
}
s/\Q$from\E/$to/;
