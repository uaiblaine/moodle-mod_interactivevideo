# fm01_instructions_uncleaned: Print the site's sharing instructions on the form without cleaning them.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$instructions = format_text($instructions, FORMAT_HTML);~;
    $to = q~$instructions = format_text($instructions, FORMAT_HTML, ['noclean' => true]);~;
}
s/\Q$from\E/$to/;
