# NMN_refused_clear_reads_as_deleted: The player says the data was deleted whatever the server answered.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~const errormessage = self.getAjaxErrorMessage(res);~;
    $to = q~const errormessage = null;~;
}
s/\Q$from\E/$to/;
