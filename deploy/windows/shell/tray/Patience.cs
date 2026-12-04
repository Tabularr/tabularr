using System;
using System.Threading;

namespace Tabularr.Tray
{
    /// <summary>Asks for something that may take longer than the thread that draws can wait.</summary>
    public static class Patience
    {
        /// <summary>
        /// The answer, or the one given for an ask that takes longer or fails. A late ask goes on by
        /// itself on a thread of its own, and nobody hears its answer.
        /// </summary>
        public static T Within<T>(int milliseconds, T otherwise, Func<T> ask)
        {
            T answer = otherwise;
            Thread asking = new Thread(delegate()
            {
                try
                {
                    answer = ask();
                }
                catch (Exception)
                {
                    // The answer given for a failure stands.
                }
            });
            asking.IsBackground = true;
            asking.Start();
            return asking.Join(milliseconds) ? answer : otherwise;
        }
    }
}
