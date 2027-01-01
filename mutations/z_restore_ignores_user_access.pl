# Z_restore_ignores_user_access: Keep a same-site item on scope alone, without the restoring user's access.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
# The is_samesite() line anchors the edit on the same-site fallback: the hash match above it calls
# can_use_content() first, and an unanchored pattern lands there instead.
BEGIN {
    $from = q~            $this->task->is_samesite()
            && \ivplugin_contentbank\main::can_use_content(~;
    $to = q~            $this->task->is_samesite()
            && \ivplugin_contentbank\main::content_in_course_scope(~;
}
s/\Q$from\E/$to/;
