# BC_restore_settings_any_user: Write the course settings row for any restoring user.
# Literal text on both sides; only the first occurrence (process_interactivevideosetting) changes.
BEGIN {
    $from = q~if (empty($data) || !$this->user_may_write_settings()) {~;
    $to = q~if (empty($data)) {~;
}
s/\Q$from\E/$to/;
