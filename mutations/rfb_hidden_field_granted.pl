# RFB_hidden_field_granted: City and country are shown even when hiddenuserfields hides them.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                $allowed = !in_array($field, $hidden, true)
                    || has_capability('moodle/course:viewhiddenuserfields', $coursecontext);~;
    $to0 = q~                $allowed = true;~;
}
s/\Q$from0\E/$to0/;
