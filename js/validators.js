/* =====================================================================
   validators.js — client-side validation rules (return "" when valid,
   otherwise the error message). The same rules must be repeated in
   PHP in Phase 2, because client checks can always be bypassed.
   ===================================================================== */
const Validate = {
  email(v) {
    v = v.trim();
    if (!v) return "Email is required.";
    if (v.length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v)) return "Enter a valid email address.";
    return "";
  },
  username(v) {
    v = v.trim();
    if (!v) return "Username is required.";
    if (v.length < 3 || v.length > 20) return "Username must be 3–20 characters.";
    if (!/^[A-Za-z0-9_]+$/.test(v)) return "Use only letters, numbers and underscores.";
    return "";
  },
  password(v) {
    if (!v) return "Password is required.";
    if (v.length < 8) return "Password must be at least 8 characters.";
    if (!/[a-z]/.test(v) || !/[A-Z]/.test(v)) return "Include both uppercase and lowercase letters.";
    if (!/\d/.test(v)) return "Include at least one number.";
    return "";
  },
  confirm(v, pw) {
    if (!v) return "Please confirm your password.";
    if (v !== pw) return "Passwords do not match.";
    return "";
  },
  dob(v) {
    if (!v) return "Date of birth is required.";
    const d = new Date(v + "T00:00:00");
    if (isNaN(d.getTime())) return "Enter a valid date.";
    const now = new Date();
    if (d > now) return "Date of birth cannot be in the future.";
    let age = now.getFullYear() - d.getFullYear();
    const had = now.getMonth() > d.getMonth() || (now.getMonth() === d.getMonth() && now.getDate() >= d.getDate());
    if (!had) age--;
    if (age < 13) return "You must be at least 13 years old to join.";
    if (age > 120) return "Enter a valid date of birth.";
    return "";
  },
  avatar(v) {
    return v ? "" : "Choose your Marvel hero to continue.";
  },
  bio(v) {
    return v.length > 200 ? "Bio must be 200 characters or fewer." : "";
  },
  /* 0–4 strength score + list of satisfied rules */
  passwordRules(v) {
    const rules = {
      length: v.length >= 8,
      case: /[a-z]/.test(v) && /[A-Z]/.test(v),
      number: /\d/.test(v),
      symbol: /[^A-Za-z0-9]/.test(v),
    };
    return { rules, score: Object.values(rules).filter(Boolean).length };
  },
};
