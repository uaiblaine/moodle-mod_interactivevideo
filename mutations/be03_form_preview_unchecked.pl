# be03_form_preview_unchecked: Give an author a token for any video of the library in a new activity's form.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            self::require_previewable($guid, (int) $coursecontext->instanceid, (int) $USER->id);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
