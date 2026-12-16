# S327_poster_animated_over_a_custom_image.
BEGIN {
    $from = q~ && empty($options['usecustomposterimage']);~;
    $to = q~;~;
}
s/\Q$from\E/$to/;
