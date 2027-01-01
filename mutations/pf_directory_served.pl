# PF_DIRECTORY_SERVED: the entry of a folder is served as a file.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$file || $file->is_directory()) {~;
    $to = q~if (!$file) {~;
}
s/\Q$from\E/$to/;
