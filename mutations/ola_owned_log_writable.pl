# ola_owned_log_writable: A type that owns its log rows is writable through save_log and upload_recording.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (static::is_log_owned_type($type)) {
            throw new \moodle_exception('ownedlogitem', static::lang_component());
        }~;
    $to = q~~;
}
s/\Q$from\E/$to/;
