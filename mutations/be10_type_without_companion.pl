# be10_type_without_companion: Recognise the Bunny type for every activity, holding a library video or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~ && self::holds_library_video($instanceid)) {~;
    $to = q~) {~;
}
s/\Q$from\E/$to/;
