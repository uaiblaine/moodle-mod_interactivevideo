# bp07_address_for_any_video: Give every video a stable poster address, the library's or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (self::own_guid($videourl) === null || self::handed_over()) {~;
    $to = q~if (self::handed_over()) {~;
}
s/\Q$from\E/$to/;
