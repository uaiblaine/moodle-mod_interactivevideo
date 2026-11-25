# GVA_own_id_not_exempt: The separate-groups rule no longer lets a caller reach their own data unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$userid === (int) $USER->id || isguestuser($userid)~;
    $to = q~isguestuser($userid)~;
}
s/\Q$from\E/$to/;
