# DU17_page_read_before_the_commit: the course page is read to announce an activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\core\\event\\course_module_created::create_from_cm($cm)->trigger();
~;
    $to = q~        \\core\\event\\course_module_created::create_from_cm(get_fast_modinfo($cm->course)->get_cm($cm->id))->trigger();
~;
}
s/\Q$from\E/$to/;
