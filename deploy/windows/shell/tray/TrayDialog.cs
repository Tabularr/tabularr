using System;
using System.Collections.Generic;
using System.Drawing;
using System.Windows.Forms;

namespace Tabularr.Tray
{
    /// <summary>
    /// The tray's one dialog, which asks a question with buttons named for what they do or tells a message
    /// with an OK button. It draws the shape Windows uses for a task dialog, a heading, the text under it, and
    /// a gray strip of buttons along the bottom, so every dialog of the tray looks alike.
    ///
    /// The text is wrapped here rather than by its label, so that no paragraph ends with one word alone on its
    /// last line. A line that the text indents by four spaces is a path or a command, as the startup report
    /// writes them, so it stands on a line of its own in a monospace font and is never wrapped, and the text
    /// is at least as wide as the widest such line, so a program's path stays whole. A line that starts with
    /// "- " is an item of a list, and an empty line ends a paragraph.
    /// </summary>
    internal static class TrayDialog
    {
        /// <summary>
        /// The width of the text at 100%, which holds a program path such as
        /// C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe (pid 10436) on one line.
        /// </summary>
        private const int TextWidth = 520;

        private const string CodeIndent = "    ";
        private const string ItemMark = "- ";

        private static Form open;

        /// <summary>
        /// Asks, and returns the label of the button clicked. The last button is the cancel, which Escape
        /// and the close box answer with ''. A question asked over an open one brings that one forward.
        /// </summary>
        internal static string Ask(string caption, string heading, string body, Icon icon, int defaultIndex,
            params string[] buttons)
        {
            return Show(caption, heading, body, icon, defaultIndex, buttons);
        }

        /// <summary>Tells a message, which its one OK button, Enter, Escape, and the close box all close.</summary>
        internal static void Tell(string caption, string heading, string body, Icon icon)
        {
            Show(caption, heading, body, icon, 0, new[] { "OK" });
        }

        /// <summary>
        /// The text's pieces in order, each a kind and its text: "text" for a paragraph's line, "item" for an
        /// item of a list without its mark, "code" for a path or a command without its indent, and "gap"
        /// for the empty line between two paragraphs.
        /// </summary>
        internal static List<string[]> Parts(string body)
        {
            List<string[]> parts = new List<string[]>();
            foreach (string line in body.Replace("\r\n", "\n").Split('\n'))
            {
                if (line.Trim() == "")
                {
                    parts.Add(new[] { "gap", "" });
                }
                else if (line.StartsWith(CodeIndent, StringComparison.Ordinal))
                {
                    parts.Add(new[] { "code", line.Substring(CodeIndent.Length).TrimEnd() });
                }
                else if (line.StartsWith(ItemMark, StringComparison.Ordinal))
                {
                    parts.Add(new[] { "item", line.Substring(ItemMark.Length).Trim() });
                }
                else
                {
                    parts.Add(new[] { "text", line.TrimEnd() });
                }
            }
            return parts;
        }

        /// <summary>
        /// Breaks a paragraph into lines no wider than the width, as the measure measures a line, and keeps the spaces
        /// it starts with at the start of every line. When the last line would hold one word alone, the last
        /// word of the line above moves down to join it, if the two fit and the line above keeps two words.
        /// A word wider than the width stands on a line of its own.
        /// </summary>
        internal static List<string> Wrap(string paragraph, int width, Func<string, int> measure)
        {
            string words = paragraph.TrimStart(' ');
            string indent = paragraph.Substring(0, paragraph.Length - words.Length);
            List<List<string>> lines = new List<List<string>>();
            List<string> line = new List<string>();
            foreach (string word in words.Split(new[] { ' ' }, StringSplitOptions.RemoveEmptyEntries))
            {
                if (line.Count > 0 && measure(indent + string.Join(" ", line) + " " + word) > width)
                {
                    lines.Add(line);
                    line = new List<string>();
                }
                line.Add(word);
            }
            if (line.Count > 0)
            {
                lines.Add(line);
            }

            int last = lines.Count - 1;
            if (last >= 1 && lines[last].Count == 1 && lines[last - 1].Count >= 3)
            {
                List<string> above = lines[last - 1];
                string moved = above[above.Count - 1];
                if (measure(indent + moved + " " + lines[last][0]) <= width)
                {
                    above.RemoveAt(above.Count - 1);
                    lines[last].Insert(0, moved);
                }
            }

            List<string> wrapped = new List<string>();
            foreach (List<string> each in lines)
            {
                wrapped.Add(indent + string.Join(" ", each));
            }
            return wrapped;
        }

        private static string Show(string caption, string heading, string body, Icon icon, int defaultIndex,
            string[] buttons)
        {
            if (open != null)
            {
                open.Activate();
                return "";
            }

            float scale = DisplayScale();
            Font font = SystemFonts.MessageBoxFont;
            using (Font headingFont = new Font(font.FontFamily, font.Size * 1.33f))
            using (Font codeFont = new Font("Consolas", font.Size))
            using (Form form = new Form())
            {
                form.Text = caption;
                form.Font = font;
                form.FormBorderStyle = FormBorderStyle.FixedDialog;
                form.MaximizeBox = false;
                form.MinimizeBox = false;
                form.ShowIcon = false;
                form.TopMost = true;
                form.StartPosition = FormStartPosition.CenterScreen;
                form.AutoSize = true;
                form.AutoSizeMode = AutoSizeMode.GrowAndShrink;
                form.BackColor = SystemColors.Window;

                TableLayoutPanel root = new TableLayoutPanel();
                root.AutoSize = true;
                root.AutoSizeMode = AutoSizeMode.GrowAndShrink;
                root.ColumnCount = 1;
                root.RowCount = 2;
                root.Margin = new Padding(0);
                form.Controls.Add(root);

                TableLayoutPanel message = new TableLayoutPanel();
                message.AutoSize = true;
                message.ColumnCount = 2;
                message.Padding = new Padding(Scaled(16, scale), Scaled(18, scale), Scaled(24, scale), Scaled(20, scale));
                message.Margin = new Padding(0);
                root.Controls.Add(message, 0, 0);

                PictureBox picture = new PictureBox();
                picture.Size = new Size(Scaled(32, scale), Scaled(32, scale));
                picture.SizeMode = PictureBoxSizeMode.Zoom;
                picture.Image = new Icon(icon, picture.Size).ToBitmap();
                picture.Margin = new Padding(0, 0, Scaled(12, scale), 0);
                message.Controls.Add(picture, 0, 0);

                FlowLayoutPanel text = new FlowLayoutPanel();
                text.AutoSize = true;
                text.FlowDirection = FlowDirection.TopDown;
                text.WrapContents = false;
                text.Margin = new Padding(0);
                message.Controls.Add(text, 1, 0);

                List<string[]> parts = Parts(body);
                int codeIndent = Scaled(16, scale);
                int width = Scaled(TextWidth, scale);
                foreach (string[] part in parts)
                {
                    if (part[0] == "code")
                    {
                        width = Math.Max(width, codeIndent + Measure(part[1], codeFont));
                    }
                }

                Label headingLabel = Line(heading, headingFont, width);
                headingLabel.ForeColor = Color.FromArgb(0, 51, 153);
                headingLabel.Margin = new Padding(0, Scaled(4, scale), 0, 0);
                text.Controls.Add(headingLabel);

                // A paragraph is set off by the space of the heading's gap, and the lines of one paragraph, its
                // list, and its paths follow each other closely.
                int gap = Scaled(10, scale);
                int close = Scaled(4, scale);
                int above = gap;
                foreach (string[] part in parts)
                {
                    Control piece;
                    switch (part[0])
                    {
                        case "gap":
                            above = gap;
                            continue;
                        case "code":
                            piece = Line(part[1], codeFont, int.MaxValue);
                            piece.Margin = new Padding(codeIndent, above, 0, 0);
                            break;
                        case "item":
                            piece = Item(part[1], font, width, scale);
                            piece.Margin = new Padding(0, above, 0, 0);
                            break;
                        default:
                            piece = Line(part[1], font, width);
                            piece.Margin = new Padding(0, above, 0, 0);
                            break;
                    }
                    text.Controls.Add(piece);
                    above = close;
                }

                FlowLayoutPanel strip = new FlowLayoutPanel();
                strip.AutoSize = true;
                strip.Dock = DockStyle.Fill;
                strip.FlowDirection = FlowDirection.RightToLeft;
                strip.BackColor = SystemColors.Control;
                strip.Padding = new Padding(Scaled(10, scale));
                strip.Margin = new Padding(0);
                root.Controls.Add(strip, 0, 1);

                // Each answer but the last gets a result of its own, and the last is the cancel. A
                // right-to-left strip lays out the first control it is given at the right, so the buttons
                // are added last first to read left to right in the order given.
                DialogResult[] answers = { DialogResult.Yes, DialogResult.No };
                Dictionary<DialogResult, string> labels = new Dictionary<DialogResult, string>();
                for (int index = buttons.Length - 1; index >= 0; index--)
                {
                    Button button = new Button();
                    button.Text = buttons[index];
                    button.AutoSize = true;
                    button.MinimumSize = new Size(Scaled(88, scale), Scaled(26, scale));
                    button.Padding = new Padding(Scaled(6, scale), 0, Scaled(6, scale), 0);
                    button.Margin = new Padding(Scaled(6, scale), 0, 0, 0);
                    button.UseVisualStyleBackColor = true;
                    if (index == buttons.Length - 1)
                    {
                        button.DialogResult = DialogResult.Cancel;
                        form.CancelButton = button;
                    }
                    else
                    {
                        button.DialogResult = answers[index];
                        labels[answers[index]] = buttons[index];
                    }
                    if (index == defaultIndex)
                    {
                        Button first = button;
                        form.AcceptButton = first;
                        form.Shown += delegate { first.Focus(); };
                    }
                    strip.Controls.Add(button);
                }

                open = form;
                try
                {
                    string label;
                    return labels.TryGetValue(form.ShowDialog(), out label) ? label : "";
                }
                finally
                {
                    open = null;
                }
            }
        }

        /// <summary>
        /// A label that shows the words wrapped at the width in the font. The label does not wrap the lines again,
        /// because it has no maximum size, and it shows an ampersand as itself.
        /// </summary>
        private static Label Line(string words, Font font, int width)
        {
            Label label = new Label();
            label.AutoSize = true;
            label.UseMnemonic = false;
            label.Font = font;
            label.Text = width == int.MaxValue
                ? words
                : string.Join(Environment.NewLine, Wrap(words, width, delegate (string line) { return Measure(line, font); }));
            return label;
        }

        /// <summary>An item of a list: a bullet, and the item's words wrapped beside it.</summary>
        private static Control Item(string words, Font font, int width, float scale)
        {
            FlowLayoutPanel item = new FlowLayoutPanel();
            item.AutoSize = true;
            item.FlowDirection = FlowDirection.LeftToRight;
            item.WrapContents = false;

            Label bullet = Line("\u2022", font, int.MaxValue);
            bullet.AutoSize = false;
            bullet.Size = new Size(Scaled(16, scale), Measure("\u2022", font, true));
            bullet.Margin = new Padding(0);
            item.Controls.Add(bullet);

            Label line = Line(words, font, width - bullet.Width);
            line.Margin = new Padding(0);
            item.Controls.Add(line);
            return item;
        }

        /// <summary>The width a line of text takes in a label, with the space the label leaves around it.</summary>
        private static int Measure(string line, Font font)
        {
            return Measure(line, font, false);
        }

        private static int Measure(string line, Font font, bool height)
        {
            Size size = TextRenderer.MeasureText(line, font, new Size(int.MaxValue, int.MaxValue),
                TextFormatFlags.NoPrefix | TextFormatFlags.SingleLine);
            return height ? size.Height : size.Width;
        }

        /// <summary>The sizes above are for 100%, and a font already comes at the display's scale.</summary>
        private static int Scaled(int size, float scale)
        {
            return (int)Math.Round(size * scale);
        }

        private static float DisplayScale()
        {
            using (Graphics screen = Graphics.FromHwnd(IntPtr.Zero))
            {
                return screen.DpiX / 96;
            }
        }
    }
}
