# GII_settings_returned_uncopied: saving the course settings hands back the object the cache keeps.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return clone $data;~;
    $to = q~        return $data;~;
}
s/\Q$from\E/$to/;
