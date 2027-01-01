# OXD_OEMBED_SIZE_UNCHECKED: Relay an answer's width and height as the provider sent them.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$measure = self::measure($data->{$name}, $name === 'width');~;
    $to = q~$measure = $data->{$name};~;
}
s/\Q$from\E/$to/;
