# R05_dailymotion_id_unbounded: the id takes a path, query and fragment.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|dai\.ly)\/(?:embed\/video\/|video\/|)([a-zA-Z0-9]+)/i~;
    $to = q~|dai\.ly)\/(?:embed\/video\/|video\/|)([^_]+)/i~;
}
s/\Q$from\E/$to/;
