# bs07_anyones_upload: Count any user's upload of any course as the saving user's own.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return \\local_bunnystream\\api::is_upload_of($guid, $coursecontext, $userid) === true;~;
    $to = q~        return true;~;
}
s/\Q$from\E/$to/;
