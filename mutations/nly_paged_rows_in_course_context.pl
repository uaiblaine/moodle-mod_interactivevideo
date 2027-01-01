# NLY_paged_rows_in_course_context: The paged report selects the identity fields the course allows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~user_fields($this->context)~;
    $to = q~user_fields($this->coursecontext)~;
}
s/\Q$from\E/$to/;
