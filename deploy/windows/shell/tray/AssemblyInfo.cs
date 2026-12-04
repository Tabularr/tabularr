// What Windows calls this program. Settings, Startup apps, and Task Manager read the title, and a
// notification reads it too where no shortcut declares the app id that Program.AppId names.
//
// build-shell.ps1 writes the version and the company beside these in a file of its own.

using System.Reflection;
using System.Runtime.InteropServices;

[assembly: AssemblyTitle("Tabularr")]
[assembly: AssemblyProduct("Tabularr")]

// A DllImport finds its library in System32 alone, and never in the folder the program was started
// from.
[assembly: DefaultDllImportSearchPaths(DllImportSearchPath.System32)]
