# bs13_destination_without_companion: Upload to Bunny when the companion is off.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            && self::available();~;
    $to = q~            ;~;
}
s/\Q$from\E/$to/;
