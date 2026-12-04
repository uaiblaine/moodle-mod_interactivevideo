# TP07_mux_unhashed: The Mux SDK runs whatever the CDN serves.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    tag.integrity = SDK_INTEGRITY;
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
