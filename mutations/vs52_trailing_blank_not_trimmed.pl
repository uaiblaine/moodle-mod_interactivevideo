# VS52_trailing_blank_not_trimmed.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $videourl = trim($videourl);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
