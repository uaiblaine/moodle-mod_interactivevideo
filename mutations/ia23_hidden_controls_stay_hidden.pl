# IA23_HIDDEN_CONTROLS_STAY_HIDDEN: Controls that hid themselves stay hidden for the keyboard.
BEGIN {
    $from = q~.path-mod-interactivevideo #controller.fadeOut:has(:focus-visible),
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
