# G_editor_uses_a_missing_file: interactions.php dereferences the video file without checking it exists.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    if (!$file) {
        echo $OUTPUT->notification(get_string('novideourl', 'mod_interactivevideo'), 'warning');
        echo $OUTPUT->footer();
        die;
    }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
