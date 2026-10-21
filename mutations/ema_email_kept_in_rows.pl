# EMA_email_kept_in_rows: Every shaped row keeps the address, whoever reads it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        if (!$this->showsemail) {
            unset($record->email);
        }
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
