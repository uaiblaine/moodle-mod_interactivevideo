# OXT_WISTIA_ID_UNCHECKED: Wistia's player takes any media id from the author's link.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~return /^[A-Za-z0-9]+$/.test(id) ? id : null;~;
    $to = q~return id || null;~;
}
s/\Q$from\E/$to/;
