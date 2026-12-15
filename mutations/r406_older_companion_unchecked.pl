# r406_older_companion_unchecked: Ask an older companion for a removal it cannot report.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!method_exists(self::API, 'video_missing_since')) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
