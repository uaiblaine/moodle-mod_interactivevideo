# BF_ADVANCED_JSON_DECIDES: the posted advanced JSON names the row and the context the draft files come from.
# Two edits: the key filter and the values put back after the merge hold the same rule, and each alone hides the other.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from1 = q~if (!in_array((string) $key, static::RESERVED_ADVANCED_KEYS, true)) {~;
    $to1 = q~if (true) {~;
    $from2 = q~           $data->contextid and $data->id right after this: only the derived values may reach them. */
        foreach ($this->authoritative_fields() as $field => $value) {
            $data->{$field} = $value;
        }
        $data->id = $this->targetitem !== null ? (int) $this->targetitem->id : 0;
~;
    $to2 = q~           $data->contextid and $data->id right after this: only the derived values may reach them. */
~;
}
s/\Q$from1\E/$to1/;
s/\Q$from2\E/$to2/;
