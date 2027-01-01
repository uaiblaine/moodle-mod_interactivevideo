# NLP_guest_log_stored: The shared guest account stores a log row.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (isguestuser($userid)) {
            return (object) ['id' => 0~;
    $to = q~        if (false) {
            return (object) ['id' => 0~;
}
s/\Q$from\E/$to/;
