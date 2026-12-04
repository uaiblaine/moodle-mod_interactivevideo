# PB10_any_file_signed: A file of any area or component gets a signed link.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if ($file->get_filearea() !== self::FILEAREA || !in_array($file->get_component(), self::COMPONENTS, true)) {
~;
    $to = q~        if (false) {
~;
}
s/\Q$from\E/$to/;
