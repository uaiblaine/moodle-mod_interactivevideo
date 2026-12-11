# bs13_destination_without_companion: Upload to Bunny when the companion is off.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::DESTINATION_BUNNY && self::available();~;
    $to = q~self::DESTINATION_BUNNY;~;
}
s/\Q$from\E/$to/;
