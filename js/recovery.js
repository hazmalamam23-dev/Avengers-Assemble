/* =====================================================================
   recovery.js — password-recovery adapter for the PHP backend.

   The server owns the whole flow:
     forgot_password   always answers with the same generic message; for an
                       active account it creates a random single-use token
                       (stored hashed, expires after one hour).
     reset_password    validates the token, stores password_hash(), marks the
                       token used and invalidates sessions.

   Mail: the development mailer writes the message to backend/storage/mail/
   and reports sent:false ("No email was sent"). It never pretends an email
   was delivered.

   There is no separate token-validation route: a reset form is shown for
   any token parameter and the token is checked when the new password is
   submitted (the server answers "This reset link is invalid or has expired."
   when it is wrong, used or expired).
   ===================================================================== */
const Recovery = (() => {
  const MODE = "server";
  const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
  const validEmail = (v) => EMAIL_RE.test((v || "").trim());

  async function requestReset(email) {
    if (!validEmail(email)) return { ok: false, field: "email", error: "Enter a valid email address." };
    const res = await Api.post("forgot_password", { email: (email || "").trim() });
    if (!res.ok) return res;
    return Object.assign({ sent: false }, res);
  }

  async function validateToken(token) {
    return { valid: !!token, mode: MODE };
  }

  async function resetPassword(token, newPassword) {
    if (!token) return { ok: false, mode: MODE, error: "This reset link is invalid or has expired." };
    const res = await Api.post("reset_password", { token, password: newPassword });
    if (!res.ok) return Object.assign({ mode: MODE }, res);
    return { ok: true, mode: MODE, message: res.message || "Password reset. Sign in with your new password." };
  }

  return { MODE, validEmail, requestReset, validateToken, resetPassword };
})();
