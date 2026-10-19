# PHE_state_unclamped: A saved page length reaches the server as it was saved.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~state.length = length > 0 ? Math.min(length, ReportBase.SERVER_MAX_LENGTH) : 25;~;
    $to0 = q~state.length = length;~;
}
s/\Q$from0\E/$to0/;
