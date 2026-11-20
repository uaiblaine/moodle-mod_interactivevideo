# RD_THREE_WORDS_ONLY: a format whose profile has two words is shown raw again.
BEGIN {
    $from = q~        if (count($parts) < 3) {~;
    $to = q~        if (count($parts) !== 3) {~;
}
s/\Q$from\E/$to/;
