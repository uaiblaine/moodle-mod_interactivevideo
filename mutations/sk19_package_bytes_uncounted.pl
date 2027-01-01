# SK19_package_bytes_uncounted: The package's entries are counted but their sizes are not added up.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $bytes += (int) ($entry->size ?? 0);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
