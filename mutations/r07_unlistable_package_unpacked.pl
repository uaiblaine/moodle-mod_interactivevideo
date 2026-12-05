# R07_unlistable_package_unpacked: a package whose directory cannot be read is unpacked anyway.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!is_array($entries)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
