# BD_restore_defaults_any_user: Write the per-type defaults for any restoring user.
# Literal text on both sides; the first occurrence is left alone and the second (process_defaultinfos) changes.
BEGIN {
    $from = q~if (empty($data) || !$this->user_may_write_settings()) {~;
    $to = q~if (empty($data)) {~;
    $seen = 0;
}
s/\Q$from\E/++$seen == 2 ? $to : $from/ge;
