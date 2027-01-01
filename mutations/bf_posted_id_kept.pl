# BF_POSTED_ID_KEPT: the submitted data carries the id the browser posted, not the row the form was opened for.
BEGIN {
    $from = q~            'id' => $this->targetitem !== null ? (int) $this->targetitem->id : 0,
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
