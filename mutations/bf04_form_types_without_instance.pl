# bf04_form_types_without_instance: Build the edit form's video types without the activity, as for a new one.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $this->_cm ? (int) $this->_cm->instance : 0~;
    $to = q~            0~;
}
s/\Q$from\E/$to/;
