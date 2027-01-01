# ST12_picker_list_capability_only: The content bank picker's list asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, 'moodle/contentbank:access');
~;
    $to = q~        require_capability('moodle/contentbank:access', $context);
~;
}
s/\Q$from\E/$to/;
