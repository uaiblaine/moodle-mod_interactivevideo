# SK16_watermark_two_passes: The watermark replaces placeholders one after another, so a value is read as a placeholder.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return strtr((string) $dated, $escaped);
~;
    $to = q~        return str_replace(array_keys($escaped), array_values($escaped), (string) $dated);
~;
}
s/\Q$from\E/$to/;
