// OMUN Kennungen – the list of handed-out codes (on the desktop or in a chosen folder) and where the settings are kept.

import Foundation

let settingsURL: URL = {
    if let custom = ProcessInfo.processInfo.environment["OMUN_KENNUNGEN_SETTINGS"], !custom.isEmpty {
        return URL(fileURLWithPath: custom)
    }
    let dir = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0].appendingPathComponent("OMUN Kennungen")
    try? FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
    return dir.appendingPathComponent("settings.json")
}()

/// settings.json: { "site": …, "key": …, "list": "<path of the list, if it was moved away from the desktop>" }
func readSettings() -> [String: Any] {
    ((try? JSONSerialization.jsonObject(with: Data(contentsOf: settingsURL))) as? [String: Any]) ?? [:]
}

func writeSettings(_ settings: [String: Any]) {
    if let json = try? JSONSerialization.data(withJSONObject: settings, options: [.prettyPrinted]) {
        try? json.write(to: settingsURL, options: [.atomic])
        try? FileManager.default.setAttributes([.posixPermissions: 0o600], ofItemAtPath: settingsURL.path)
    }
}

let listName = "OMUN-Kennungen.csv"

/// Where the list is: on the desktop, unless another folder was chosen in the app ("Speicherort ändern").
var listURL: URL = {
    if let custom = ProcessInfo.processInfo.environment["OMUN_KENNUNGEN_FILE"], !custom.isEmpty {
        return URL(fileURLWithPath: custom)
    }
    if let chosen = readSettings()["list"] as? String, !chosen.isEmpty {
        return URL(fileURLWithPath: chosen)
    }
    return FileManager.default.homeDirectoryForCurrentUser.appendingPathComponent("Desktop/" + listName)
}()

/// Moves the list into another folder and remembers it. A list that already lies there is
/// never overwritten: it is used from then on and the old one stays where it was.
/// Returns a sentence for the user.
func moveList(to dir: URL) throws -> String {
    let fm = FileManager.default
    let target = dir.appendingPathComponent(listName)
    var note = "Neue Kennungen werden ab jetzt hier gespeichert."
    if target.standardizedFileURL.path != listURL.standardizedFileURL.path {
        if fm.fileExists(atPath: target.path) {
            note = "In diesem Ordner lag schon eine Liste – sie wird ab jetzt verwendet. Die bisherige Liste liegt unverändert am alten Ort."
        } else if fm.fileExists(atPath: listURL.path) {
            try fm.moveItem(at: listURL, to: target)
            note = "Die Liste wurde in diesen Ordner verschoben."
        } else {
            // Nothing to move yet: make sure the folder can be written to before it is remembered.
            try Data().write(to: target)
            try fm.removeItem(at: target)
        }
    }
    var settings = readSettings()
    settings["list"] = target.path
    writeSettings(settings)
    listURL = target
    return note
}

// MARK: - The list (CSV with ";", like Excel in German writes it)
// Columns: Kennung;Name;Erzeugt am;Für;Schule   ("Für" = Delegierte | Team; older rows have neither)

let listHeader = "Kennung;Name;Erzeugt am;Für;Schule"

/// "Delegierte"/"Team" in the list ↔ "delegate"/"team" for the page and the website.
let typeLabels = ["delegate": "Delegierte", "team": "Team"]

func typeFromLabel(_ s: String) -> String {
    switch s.trimmingCharacters(in: .whitespaces).lowercased() {
    case "delegierte", "delegierter", "delegate", "delegates": return "delegate"
    case "team": return "team"
    default: return ""
    }
}

func normalizeCode(_ s: String) -> String {
    String(s.uppercased().unicodeScalars.filter { ("A"..."Z").contains($0) || ("0"..."9").contains($0) })
}

func codeOK(_ c: String) -> Bool {
    let allowed = Set("ABCDEFGHJKLMNPQRSTUVWXYZ23456789")
    return c.count == 8 && c.allSatisfy { allowed.contains($0) } && c.contains { $0.isNumber } && c.contains { $0.isLetter }
}

/// Splits CSV text into rows of cells (";" separated, quotes doubled inside quoted cells).
func parseCSV(_ text: String) -> [[String]] {
    var rows: [[String]] = [], row: [String] = [], cell = "", quoted = false
    var chars = Array(text.replacingOccurrences(of: "\r\n", with: "\n").replacingOccurrences(of: "\u{FEFF}", with: ""))[...]
    while let ch = chars.first {
        chars = chars.dropFirst()
        if quoted {
            if ch == "\"" {
                if chars.first == "\"" { cell.append("\""); chars = chars.dropFirst() } else { quoted = false }
            } else { cell.append(ch) }
        } else if ch == "\"" { quoted = true }
        else if ch == ";" { row.append(cell); cell = "" }
        else if ch == "\n" { row.append(cell); rows.append(row); row = []; cell = "" }
        else { cell.append(ch) }
    }
    if !cell.isEmpty || !row.isEmpty { row.append(cell); rows.append(row) }
    return rows
}

func csvCell(_ v: String) -> String {
    v.contains(where: { "\";\n".contains($0) }) ? "\"" + v.replacingOccurrences(of: "\"", with: "\"\"") + "\"" : v
}

func readList() -> [[String: String]] {
    guard let text = try? String(contentsOf: listURL, encoding: .utf8) else { return [] }
    return parseCSV(text).compactMap { cells in
        let code = normalizeCode(cells.first ?? "")
        guard codeOK(code) else { return nil }
        return ["code": code,
                "name": (cells.count > 1 ? cells[1] : "").trimmingCharacters(in: .whitespaces),
                "date": (cells.count > 2 ? cells[2] : "").trimmingCharacters(in: .whitespaces),
                "type": typeFromLabel(cells.count > 3 ? cells[3] : ""),
                "school": (cells.count > 4 ? cells[4] : "").trimmingCharacters(in: .whitespaces)]
    }
}

/// Appends new rows; returns how many were added, or throws if the file cannot be written.
func addToList(_ rows: [[String: Any]]) throws -> Int {
    var have = Set(readList().compactMap { $0["code"] })
    let stamp: String = { let f = DateFormatter(); f.dateFormat = "dd.MM.yyyy HH:mm"; return f.string(from: Date()) }()
    var out = ""
    if !FileManager.default.fileExists(atPath: listURL.path) || ((try? Data(contentsOf: listURL))?.isEmpty ?? true) {
        out += "\u{FEFF}" + listHeader + "\r\n" // BOM, so Excel shows umlauts correctly
    } else {
        try updateHeader()
        // A list saved by Excel/Numbers may end without a line break: never glue the first new row onto the last one.
        if let last = (try? Data(contentsOf: listURL))?.last, last != 0x0A { out += "\r\n" }
    }
    var added = 0
    for row in rows {
        let code = normalizeCode(row["code"] as? String ?? "")
        guard codeOK(code), !have.contains(code) else { continue }
        have.insert(code)
        var name = String((row["name"] as? String ?? "").trimmingCharacters(in: .whitespacesAndNewlines).prefix(300))
        if let first = name.first, "=+-@".contains(first) { name = "'" + name } // no formulas in Excel
        let type = typeLabels[row["type"] as? String ?? ""] ?? ""
        var school = String((row["school"] as? String ?? "").trimmingCharacters(in: .whitespacesAndNewlines).prefix(120))
        if let first = school.first, "=+-@".contains(first) { school = "'" + school }
        out += "\(code.prefix(4))-\(code.suffix(4));\(csvCell(name));\(stamp);\(type);\(csvCell(school))\r\n"
        added += 1
    }
    guard let data = out.data(using: .utf8) else { return 0 }
    if FileManager.default.fileExists(atPath: listURL.path) {
        let handle = try FileHandle(forWritingTo: listURL)
        defer { try? handle.close() }
        try handle.seekToEnd()
        try handle.write(contentsOf: data)
    } else {
        try data.write(to: listURL)
    }
    return added
}

/// Older lists start with "Kennung;Name;Erzeugt am" (or without "Schule"): give them the full header line, rows stay as they are.
func updateHeader() throws {
    guard let text = try? String(contentsOf: listURL, encoding: .utf8) else { return }
    let body = text.hasPrefix("\u{FEFF}") ? String(text.dropFirst()) : text
    guard let end = body.firstIndex(where: { $0 == "\n" || $0 == "\r\n" || $0 == "\r" }) else { return }
    let first = String(body[..<end])
    guard first.hasPrefix("Kennung"), !first.contains("Schule") else { return }
    let rest = body[end...].drop(while: { $0 == "\r" || $0 == "\n" || $0 == "\r\n" })
    try ("\u{FEFF}" + listHeader + "\r\n" + rest).write(to: listURL, atomically: true, encoding: .utf8)
}
