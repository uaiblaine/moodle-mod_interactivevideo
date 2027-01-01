# SP09_hop_list_unchecked: a redirect is followed wherever it leads.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$allowed) {~;
    $to = q~if (!$allowed && $allowedhosts === null) {~;
}
s/\Q$from\E/$to/;
