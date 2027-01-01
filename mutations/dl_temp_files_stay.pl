# DL_TEMP_FILES_STAY: the export leaves its temporary files.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    unlink($temppath);
~;
    $to = q~                    continue;
~;
}
s/\Q$from\E/$to/;
