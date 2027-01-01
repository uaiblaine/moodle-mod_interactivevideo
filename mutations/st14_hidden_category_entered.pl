# ST14_hidden_category_entered: a category is entered by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            && !\\core_course_category::get((int) $context->instanceid, IGNORE_MISSING)~;
    $to = q~            && false~;
}
s/\Q$from\E/$to/;
