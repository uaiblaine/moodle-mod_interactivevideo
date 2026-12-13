# bf02_posted_guid_ignores_source: Take a guid the panel posted while Bunny Stream is out of the video sources.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (!self::listed_as_source()) {
                // The panel is not offered~;
    $to = q~            if (false) {
                // The panel is not offered~;
}
s/\Q$from\E/$to/;
