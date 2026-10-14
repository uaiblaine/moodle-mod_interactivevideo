# VC_retries_ignore_deadline: The retries run past the deadline.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if ($late()) {
                break;
            }~;
    $to = q~~;
}
s/\Q$from\E/$to/;
