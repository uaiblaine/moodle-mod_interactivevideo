# ST07_course_entry_capability_only: course_entry asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        coursestaff::require_staff($context, $capability);
~;
    $to = q~        require_capability($capability, $context);
~;
}
s/\Q$from\E/$to/;
