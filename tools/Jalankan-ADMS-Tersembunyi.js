// Windows Script Host runs this wrapper without attaching a console.
var shell = WScript.CreateObject('WScript.Shell');
var files = WScript.CreateObject('Scripting.FileSystemObject');
var directory = files.GetParentFolderName(WScript.ScriptFullName);
var powershell = shell.ExpandEnvironmentStrings('%SystemRoot%') + '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
var launcher = files.BuildPath(directory, 'Jalankan-ADMS.ps1');
var result = shell.Run('"' + powershell + '" -NoProfile -ExecutionPolicy Bypass -File "' + launcher + '"', 0, true);
WScript.Quit(result);
