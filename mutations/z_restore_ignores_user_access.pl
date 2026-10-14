# Z_restore_ignores_user_access: Keep a same-site item on scope alone, without the restoring user's access.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\ivplugin_contentbank\main::can_use_content(~;
    $to = q~\ivplugin_contentbank\main::content_in_course_scope(~;
}
s/\Q$from\E/$to/;
