# S505_answer_unchecked.
BEGIN {
    $from = q~        if (!self::is_webvtt($vtt)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
