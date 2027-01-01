# NLY_rows_select_in_course_context: Both modes of the report select the identity fields the course allows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~with_identity($this->identitycontext)~;
    $to = q~with_identity($this->identitycontext->get_course_context())~;
}
s/\Q$from\E/$to/;
