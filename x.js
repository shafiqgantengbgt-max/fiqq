export default async function handler(req, res) {
  // Atur header CORS agar bisa diakses dari mana saja
  res.setHeader("Access-Control-Allow-Origin", "*");
  res.setHeader("Access-Control-Allow-Methods", "POST, GET, OPTIONS");
  res.setHeader("Access-Control-Allow-Headers", "Content-Type");

  if (req.method === "OPTIONS") {
    return res.status(200).end();
  }

  // Helper agar selalu mengembalikan status 200 OK
  const sendJson = (obj) => res.status(200).json(obj);

  // Ganti dengan URL dan Key Supabase kamu
  const SUPABASE_URL = "https://mdbskyfbgrtcfvdmtwie.supabase.co";
  const SUPABASE_KEY = "sb_secret_nKCdADrneUDPRz7cQnb0BQ_U45f4xtM";

  if (req.method !== "POST") {
    return sendJson({ valid: false, message: "Gunakan metode POST" });
  }

  const body = req.body || {};
  const key = String(body.key || "").trim().toUpperCase();
  const hwid = String(body.hwid || "").trim();

  if (!key) {
    return sendJson({ valid: false, message: "Key tidak boleh kosong" });
  }

  const headers = {
    apikey: SUPABASE_KEY,
    Authorization: `Bearer ${SUPABASE_KEY}`,
    "Content-Type": "application/json",
  };

  try {
    // 1. Cek key di Supabase
    const checkRes = await fetch(
      `${SUPABASE_URL}/rest/v1/license_keys?key_string=eq.${encodeURIComponent(key)}&select=*`,
      { headers }
    );
    const rows = await checkRes.json();

    if (!rows || rows.length === 0) {
      return sendJson({ valid: false, message: "License key tidak ditemukan" });
    }

    const license = rows[0];

    if (license.is_banned) {
      return sendJson({ valid: false, message: "License key telah diblokir" });
    }

    if (new Date() > new Date(license.expires_at)) {
      return sendJson({ valid: false, message: "License key sudah kedaluwarsa" });
    }

    // 2. Jika HWID Lock OFF
    if (!license.hwid_enabled) {
      return sendJson({
        valid: true,
        message: "Autentikasi berhasil (HWID bebas)",
        expires_at: license.expires_at,
      });
    }

    // 3. Jika HWID Lock ON
    if (!hwid) {
      return sendJson({ valid: false, message: "HWID perangkat wajib diisi" });
    }

    const currentHwids = license.registered_hwids || [];
    if (currentHwids.includes(hwid)) {
      return sendJson({
        valid: true,
        message: "Autentikasi berhasil",
        expires_at: license.expires_at,
      });
    }

    if (currentHwids.length >= license.max_devices) {
      return sendJson({
        valid: false,
        message: `Batas maksimal perangkat (${license.max_devices}) sudah penuh`,
      });
    }

    // 4. Daftarkan HWID baru ke Supabase
    const updatedHwids = [...currentHwids, hwid];
    const updateRes = await fetch(
      `${SUPABASE_URL}/rest/v1/license_keys?id=eq.${license.id}`,
      {
        method: "PATCH",
        headers,
        body: JSON.stringify({ registered_hwids: updatedHwids }),
      }
    );

    if (!updateRes.ok) {
      return sendJson({ valid: false, message: "Gagal menyimpan HWID perangkat" });
    }

    return sendJson({
      valid: true,
      message: "Perangkat baru berhasil didaftarkan",
      expires_at: license.expires_at,
    });
  } catch (err) {
    return sendJson({ valid: false, message: "Terjadi kesalahan pada server" });
  }
}
