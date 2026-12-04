using System;
using System.Collections.Generic;
using System.Drawing;
using System.Windows.Forms;

namespace Tabularr.Tray
{
    /// <summary>
    /// A question with buttons named for what they do. It draws the shape Windows uses for a task dialog:
    /// a heading, a sentence or two under it, and a gray strip of buttons along the bottom.
    /// </summary>
    internal static class TrayQuestion
    {
        private static Form open;

        /// <summary>
        /// Asks, and returns the label of the button clicked. The last button is the cancel, which Escape
        /// and the close box answer with ''. A question asked over an open one brings that one forward.
        /// </summary>
        internal static string Ask(string caption, string heading, string body, Icon icon, int defaultIndex,
            params string[] buttons)
        {
            if (open != null)
            {
                open.Activate();
                return "";
            }

            float scale = DisplayScale();
            Font font = SystemFonts.MessageBoxFont;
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

                Label headingLabel = new Label();
                headingLabel.Text = heading;
                headingLabel.AutoSize = true;
                headingLabel.MaximumSize = new Size(Scaled(380, scale), 0);
                headingLabel.Font = new Font(font.FontFamily, font.Size * 1.33f);
                headingLabel.ForeColor = Color.FromArgb(0, 51, 153);
                headingLabel.Margin = new Padding(0, Scaled(4, scale), 0, 0);
                text.Controls.Add(headingLabel);

                Label bodyLabel = new Label();
                bodyLabel.Text = body;
                bodyLabel.AutoSize = true;
                bodyLabel.MaximumSize = new Size(Scaled(380, scale), 0);
                bodyLabel.Margin = new Padding(0, Scaled(10, scale), 0, 0);
                text.Controls.Add(bodyLabel);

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
