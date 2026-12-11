export default {
  async fetch(request, env) {
    // Selalu balas 200 OK untuk preflight CORS
    if (request.method === "OPTIONS") {
      return new Response(null, {
        status: 200,
        headers: {
          "Access-Control-Allow-Origin": "*",
          "Access-Control-Allow-Methods": "POST, GET, OPTIONS",
          "Access-Control-Allow-Headers": "Content-Type"
        }
      });
    }

    const jsonResponse = (obj) => {
      return new Response(JSON.stringify(obj), {
        status: 200,
        headers: {
          "Content-Type": "application/json",
          "Access-Control-Allow-Origin": "*"
        }
      });
    };

    // Ganti dengan URL dan Key Supabase kamu
    const SUPABASE_URL = "https://mdbskyfbgrtcfvdmtwie.supabase.co";
    const SUPABASE_KEY = "sb_secret_qB7c_yejTkTLeySnj6zW_w_h01RX2vO";

    if (request.method !== "POST") {
      return jsonResponse({ valid: false, message: "Gunakan metode POST" });
    }

    let body = {};
    try {
      const contentType = request.headers.get("content-type") || "";
      if (contentType.includes("application/json")) {
        body = await request.json();
      } else {
        const formData = await request.formData();
        body.key = formData.get("key");
        body.hwid = formData.get("hwid");
      }
    } catch (e) {
      return jsonResponse({ valid: false, message: "Format request tidak valid" });
    }

    const key = (body.key || "").trim().toUpperCase();
    const hwid = (body.hwid || "").trim();

    if (!key) {
      return jsonResponse({ valid: false, message: "Key tidak boleh kosong" });
    }

    const headers = {
      "apikey": SUPABASE_KEY,
      "Authorization": `Bearer ${SUPABASE_KEY}`,
      "Content-Type": "application/json"
    };

    // 1. Cek key di Supabase
    const checkRes = await fetch(
      `${SUPABASE_URL}/rest/v1/license_keys?key_string=eq.${encodeURIComponent(key)}&select=*`,
      { headers }
    );
    const rows = await checkRes.json();

    if (!rows || rows.length === 0) {
      return jsonResponse({ valid: false, message: "License key tidak ditemukan" });
    }

    const license = rows[0];

    if (license.is_banned) {
      return jsonResponse({ valid: false, message: "License key telah diblokir" });
    }

    if (new Date() > new Date(license.expires_at)) {
      return jsonResponse({ valid: false, message: "License key sudah kedaluwarsa" });
    }

    // 2. Jika HWID Lock OFF
    if (!license.hwid_enabled) {
      return jsonResponse({
        valid: true,
        message: "Autentikasi berhasil (HWID bebas)",
        expires_at: license.expires_at
      });
    }

    // 3. Jika HWID Lock ON
    if (!hwid) {
      return jsonResponse({ valid: false, message: "HWID perangkat wajib diisi" });
    }

    const currentHwids = license.registered_hwids || [];
    if (currentHwids.includes(hwid)) {
      return jsonResponse({
        valid: true,
        message: "Autentikasi berhasil",
        expires_at: license.expires_at
      });
    }

    if (currentHwids.length >= license.max_devices) {
      return jsonResponse({
        valid: false,
        message: `Batas maksimal perangkat (${license.max_devices}) sudah penuh`
      });
    }

    // 4. Daftarkan HWID baru ke Supabase
    const updatedHwids = [...currentHwids, hwid];
    const updateRes = await fetch(
      `${SUPABASE_URL}/rest/v1/license_keys?id=eq.${license.id}`,
      {
        method: "PATCH",
        headers,
        body: JSON.stringify({ registered_hwids: updatedHwids })
      }
    );

    if (!updateRes.ok) {
      return jsonResponse({ valid: false, message: "Gagal menyimpan HWID perangkat" });
    }

    return jsonResponse({
      valid: true,
      message: "Perangkat baru berhasil didaftarkan",
      expires_at: license.expires_at
    });
  }
};
