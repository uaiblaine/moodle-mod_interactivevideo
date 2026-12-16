# VS25_flexbook_not_told: mod_flexbook's pages are not told.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~'/^mod-(?:interactivevideo|flexbook)-/'~;
    $to = q~'/^mod-interactivevideo-/'~;
}
s/\Q$from\E/$to/;
