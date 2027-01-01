# NLO_vanished_row_overridden: An override goes on with a row deleted while it waited.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (!$record) {
                return json_encode(['error' => get_string('completionrecordnotfound'~;
    $to = q~            if (false) {
                return json_encode(['error' => get_string('completionrecordnotfound'~;
}
s/\Q$from\E/$to/;
