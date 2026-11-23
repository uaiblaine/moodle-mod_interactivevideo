# RL_USER_DELETE_KEEPS_RETRIES: deleting an account leaves the learner on the retry list.
BEGIN {
    $from = q~        local\reconciler_state::forget_user((int) $hook->user->id);~;
    $to = q~        // Mutated: the retry entries stay.~;
}
s/\Q$from\E/$to/;
