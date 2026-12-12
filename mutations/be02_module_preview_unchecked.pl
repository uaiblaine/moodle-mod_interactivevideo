# be02_module_preview_unchecked: Give an author a token for any video of the library in an activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                self::require_previewable($guid, (int) $cm->course, (int) $USER->id);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
