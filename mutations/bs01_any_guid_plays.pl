# bs01_any_guid_plays: Let a viewer play any video of the library in an activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (self::own_guid($stored) !== $guid) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
