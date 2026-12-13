# bp15_preview_over_custom_poster_asked: Let poster_target() answer the preview of an activity with a custom poster.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ && empty($options['usecustomposterimage'])~;
    $to = q~~;
}
s/\Q$from\E/$to/;
