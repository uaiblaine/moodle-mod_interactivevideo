# IA27_STRING_NOT_SENT: The player asks for its error message over the connection that failed.
BEGIN {
    $from = q~'contentnotloaded', ~;
    $to = q~~;
}
s/\Q$from\E/$to/;
