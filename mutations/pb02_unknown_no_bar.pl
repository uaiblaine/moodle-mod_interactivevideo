# An answer of "cannot tell" is read as a play control.
s/player_shows_play\(\) !== true/player_shows_play() === false/;
