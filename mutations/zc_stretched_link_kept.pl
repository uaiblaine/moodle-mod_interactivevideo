# ZC_stretched_link_kept: Leave stretched-link off the class deny pattern.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|mh-100|stretched-link)$~;
    $to = q~|mh-100)$~;
}
s/\Q$from\E/$to/;
