//! A navigation path in a sentence, such as "Settings → Desktop → Your Apps", held on one line.
//!
//! The page shows the shell's messages, and a browser may end a line at any space, so a plain
//! path can leave "Settings →" alone at the end of a line. This joins the first two steps and
//! their arrow with no-break spaces, and lets a later step start a new line only before its own
//! arrow. A step longer than [`HELD_LENGTH`] characters keeps its own spaces, so a name too long
//! for a line wraps inside itself. The server's `App\Core\Utils\SettingsPath` and the page's
//! `settingsPath()` write the same text, and `SettingsPathOnOneLineTest` refuses a path written
//! by hand anywhere else.

/// The longest step, in characters, whose words stay on one line.
const HELD_LENGTH: usize = 24;

/// The arrow after the first step, which no line ends before or after.
const FIRST_ARROW: &str = "\u{a0}→\u{a0}";

/// The arrow before each later step, where a line may end before the arrow but not after it.
const LATER_ARROW: &str = " →\u{a0}";

/// One step with no-break spaces between its words, unless it is longer than [`HELD_LENGTH`].
fn held(step: &str) -> String {
    if step.chars().count() > HELD_LENGTH {
        step.to_owned()
    } else {
        step.replace(' ', "\u{a0}")
    }
}

/// The path through `steps`, held as the module says. It names at least two steps.
pub fn navigation_path(steps: &[&str]) -> String {
    let mut path = String::new();
    for (index, step) in steps.iter().enumerate() {
        path.push_str(match index {
            0 => "",
            1 => FIRST_ARROW,
            _ => LATER_ARROW,
        });
        path.push_str(&held(step));
    }
    path
}

/// A path that starts at one of Tabularr's own Settings pages, such as `settings_path(&["Desktop", "Your Apps"])`.
pub fn settings_path(steps: &[&str]) -> String {
    let mut all = vec!["Settings"];
    all.extend_from_slice(steps);
    navigation_path(&all)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn holds_settings_the_arrow_and_the_page_name_together() {
        assert_eq!(settings_path(&["Desktop"]), "Settings\u{a0}→\u{a0}Desktop");
        assert_eq!(
            navigation_path(&["System Settings", "Privacy & Security"]),
            "System\u{a0}Settings\u{a0}→\u{a0}Privacy\u{a0}&\u{a0}Security"
        );
    }

    #[test]
    fn a_later_step_may_start_a_line_before_its_arrow_but_never_after_it() {
        assert_eq!(
            settings_path(&["Desktop", "Your Apps"]),
            "Settings\u{a0}→\u{a0}Desktop →\u{a0}Your\u{a0}Apps"
        );
    }

    #[test]
    fn a_step_longer_than_a_line_holds_keeps_its_spaces() {
        let long = "A Section Name Longer Than Any Box";
        assert_eq!(settings_path(&["Trash", long]), format!("Settings\u{a0}→\u{a0}Trash →\u{a0}{long}"));
        assert_eq!(held("Twenty Four Characters X"), "Twenty\u{a0}Four\u{a0}Characters\u{a0}X");
    }
}
