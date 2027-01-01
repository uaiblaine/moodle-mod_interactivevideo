# GVB_guest_not_exempt: The separate-groups rule no longer lets the guest account through.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$userid === (int) $USER->id || isguestuser($userid)~;
    $to = q~$userid === (int) $USER->id~;
}
s/\Q$from\E/$to/;
