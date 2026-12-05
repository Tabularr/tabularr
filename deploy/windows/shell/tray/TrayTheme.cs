using System.Drawing;
using System.Windows.Forms;
using Microsoft.Win32;

namespace Tabularr.Tray
{
    /// <summary>
    /// The menu's colors, which follow the Windows theme: dark on a dark desktop and light on a light one.
    ///
    /// Windows draws its own notification area menus in the theme of the taskbar, which Settings calls the
    /// Windows mode and the registry keeps as SystemUsesLightTheme. The framework's menu has no dark look of
    /// its own and draws light on every desktop, so the menu is drawn with the colors below, read again each
    /// time it opens, so a theme changed while the icon runs shows at the next open.
    /// </summary>
    internal static class TrayTheme
    {
        private const string PersonalizeKey = @"Software\Microsoft\Windows\CurrentVersion\Themes\Personalize";

        /// <summary>
        /// Whether the taskbar is dark, from the registry value SystemUsesLightTheme. A missing or unreadable
        /// value reads as light, which is Windows' look before the value existed.
        /// </summary>
        internal static bool IsDark(object systemUsesLightTheme)
        {
            return systemUsesLightTheme is int && (int) systemUsesLightTheme == 0;
        }

        /// <summary>Whether the taskbar of this user is dark now.</summary>
        internal static bool SystemIsDark()
        {
            try
            {
                using (RegistryKey key = Registry.CurrentUser.OpenSubKey(PersonalizeKey))
                {
                    return IsDark(key == null ? null : key.GetValue("SystemUsesLightTheme"));
                }
            }
            catch (System.Security.SecurityException)
            {
                return false;
            }
        }

        /// <summary>
        /// Draws the menu dark or light. The renderer paints the background and the text, and no back color
        /// is set on the menu or its items, because the framework's renderer paints no background behind a
        /// control that has one.
        /// </summary>
        internal static void Apply(ContextMenuStrip menu, bool dark)
        {
            menu.Renderer = new TrayMenuRenderer(new TrayMenuColors(dark));
        }
    }

    /// <summary>
    /// The colors of Windows 11's own menus in each theme. Text that is not offered is gray and still reads
    /// at a contrast of 4.5 to 1 or more on the menu, which TrayMenuThemeTest measures.
    /// </summary>
    internal sealed class TrayMenuColors : ProfessionalColorTable
    {
        private readonly Color background;
        private readonly Color hover;
        private readonly Color separator;
        private readonly Color border;

        internal TrayMenuColors(bool dark)
        {
            Dark = dark;
            UseSystemColors = false;
            background = dark ? Color.FromArgb(43, 43, 43) : Color.FromArgb(249, 249, 249);
            hover = dark ? Color.FromArgb(61, 61, 61) : Color.FromArgb(229, 229, 229);
            separator = dark ? Color.FromArgb(80, 80, 80) : Color.FromArgb(214, 214, 214);
            border = dark ? Color.FromArgb(70, 70, 70) : Color.FromArgb(200, 200, 200);
            Text = dark ? Color.White : Color.Black;
            DisabledText = dark ? Color.FromArgb(157, 157, 157) : Color.FromArgb(109, 109, 109);
        }

        internal bool Dark { get; private set; }

        internal Color Text { get; private set; }

        internal Color DisabledText { get; private set; }

        public override Color ToolStripDropDownBackground { get { return background; } }
        public override Color ImageMarginGradientBegin { get { return background; } }
        public override Color ImageMarginGradientMiddle { get { return background; } }
        public override Color ImageMarginGradientEnd { get { return background; } }
        public override Color MenuBorder { get { return border; } }
        public override Color MenuItemBorder { get { return hover; } }
        public override Color MenuItemSelected { get { return hover; } }
        public override Color MenuItemSelectedGradientBegin { get { return hover; } }
        public override Color MenuItemSelectedGradientEnd { get { return hover; } }
        public override Color MenuItemPressedGradientBegin { get { return hover; } }
        public override Color MenuItemPressedGradientEnd { get { return hover; } }
        public override Color CheckBackground { get { return background; } }
        public override Color CheckSelectedBackground { get { return hover; } }
        public override Color CheckPressedBackground { get { return hover; } }
        public override Color ButtonSelectedBorder { get { return hover; } }
        public override Color SeparatorDark { get { return separator; } }
        public override Color SeparatorLight { get { return separator; } }
    }

    /// <summary>
    /// Draws the menu in <see cref="TrayMenuColors"/>: its text, gray when an item is not offered, and the
    /// check of Sign-In, which the framework would draw black on the dark menu.
    /// </summary>
    internal sealed class TrayMenuRenderer : ToolStripProfessionalRenderer
    {
        private readonly TrayMenuColors colors;

        internal TrayMenuRenderer(TrayMenuColors colors) : base(colors)
        {
            this.colors = colors;
            RoundedEdges = false;
        }

        protected override void OnRenderItemText(ToolStripItemTextRenderEventArgs e)
        {
            e.TextColor = e.Item.Enabled ? colors.Text : colors.DisabledText;
            base.OnRenderItemText(e);
        }

        protected override void OnRenderItemCheck(ToolStripItemImageRenderEventArgs e)
        {
            Rectangle box = e.ImageRectangle;
            using (Pen pen = new Pen(e.Item.Enabled ? colors.Text : colors.DisabledText, 1.6f))
            {
                e.Graphics.SmoothingMode = System.Drawing.Drawing2D.SmoothingMode.AntiAlias;
                e.Graphics.DrawLines(pen, new PointF[]
                {
                    new PointF(box.Left + box.Width * 0.2f, box.Top + box.Height * 0.55f),
                    new PointF(box.Left + box.Width * 0.42f, box.Top + box.Height * 0.75f),
                    new PointF(box.Left + box.Width * 0.8f, box.Top + box.Height * 0.3f),
                });
            }
        }

        protected override void OnRenderArrow(ToolStripArrowRenderEventArgs e)
        {
            e.ArrowColor = colors.Text;
            base.OnRenderArrow(e);
        }
    }
}
