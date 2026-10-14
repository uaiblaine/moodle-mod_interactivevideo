# UY_cli_id_cast: A non-numeric id option is read as 0, every activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!preg_match('/^[1-9]\d*$/', (string) $value)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
