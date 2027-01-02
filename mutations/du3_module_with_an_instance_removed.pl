# DU3_module_with_an_instance_removed: the module is removed though it has an instance.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            'instance' => 0,
        ];
        if ($DB->record_exists('course_modules', $made)) {
~;
    $to = q~        ];
        if ($DB->record_exists('course_modules', $made)) {
~;
}
s/\Q$from\E/$to/;
