# VS59_generated_image_over_the_sources: the forms answer the generated image whatever the source gives.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return $address !== '' ? $address : $OUTPUT~;
    $to = q~return $OUTPUT~;
}
s/\Q$from\E/$to/;
