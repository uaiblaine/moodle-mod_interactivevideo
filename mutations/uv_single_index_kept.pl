# UV_single_index_kept: The upgrade step keeps the single-column index.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                $dbman->drop_index($table, $single);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
