# BU_UPLOAD_RULE_SKIPPED: a package adds to the content bank for a user who may not upload there.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!\\ivplugin_contentbank\\main::may_create_from_filename($contentbank, $coursecontext, $filename)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
