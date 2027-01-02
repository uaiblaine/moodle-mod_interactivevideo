# DU10_fault_told_whole: a database error leaves with its query and its values.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        throw interactivevideo_dndupload_reason($e);
~;
    $to = q~        throw $e;
~;
}
s/\Q$from\E/$to/;
