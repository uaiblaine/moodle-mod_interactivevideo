# RFK_rows_select_in_course_context: The rows select the identity columns in the course context.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~with_identity($this->identitycontext)~;
    $to0 = q~with_identity($this->identitycontext->get_course_context())~;
}
s/\Q$from0\E/$to0/;
