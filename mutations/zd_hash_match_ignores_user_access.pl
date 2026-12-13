# ZD_hash_match_ignores_user_access: Bind a target-course item found by file hash on scope alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $file
            && \ivplugin_contentbank\main::can_use_content(~;
    $to = q~            $file
            && \ivplugin_contentbank\main::content_in_course_scope(~;
}
s/\Q$from\E/$to/;
