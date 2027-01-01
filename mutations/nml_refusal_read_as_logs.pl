# NML_refusal_read_as_logs: A refused list reaches the content type as logs.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (isRefusal(logs)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
