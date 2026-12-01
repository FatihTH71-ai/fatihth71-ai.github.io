import React, { useEffect, useState } from "react";
import {
  ArrowLeft,
  FileText,
  LoaderCircle,
  Save,
  Upload,
  UserRound,
} from "lucide-react";
import { apiJson, apiRequest, apiUpload } from "../../lib/api";
import { useApp } from "../../context/AppContext";

interface StudentProfileResponse {
  university?: string;
  major?: string;
  nim?: string | null;
  phone?: string;
  bio?: string | null;
  portfolio_url?: string | null;
  resume_file_id?: string | null;
  skills?: string[];
}

interface StudentProfileForm {
  name: string;
  university: string;
  major: string;
  nim: string;
  phone: string;
  bio: string;
  portfolioUrl: string;
  skills: string;
}

const StudentProfilePage: React.FC = () => {
  const {
    currentUser,
    language,
    setCurrentUser,
    setCurrentView,
  } = useApp();
  const isId = language === "id";
  const [form, setForm] = useState<StudentProfileForm>({
    name: currentUser?.name ?? "",
    university: "",
    major: "",
    nim: "",
    phone: "",
    bio: "",
    portfolioUrl: "",
    skills: "",
  });
  const [resumeFileId, setResumeFileId] = useState<string | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [isSaving, setIsSaving] = useState(false);
  const [isUploading, setIsUploading] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  useEffect(() => {
    let active = true;
    void apiRequest<{ profile: StudentProfileResponse | null }>("/profiles/me")
      .then(({ profile }) => {
        if (!active) return;
        const data = profile ?? {};
        setForm({
          name: currentUser?.name ?? "",
          university: data.university ?? "",
          major: data.major ?? "",
          nim: data.nim ?? "",
          phone: data.phone ?? "",
          bio: data.bio ?? "",
          portfolioUrl: data.portfolio_url ?? "",
          skills: (data.skills ?? []).join(", "),
        });
        setResumeFileId(data.resume_file_id ?? null);
      })
      .catch((cause: unknown) => {
        if (active) {
          setError(
            cause instanceof Error
              ? cause.message
              : isId
                ? "Profil tidak dapat dimuat."
                : "Could not load your profile."
          );
        }
      })
      .finally(() => {
        if (active) setIsLoading(false);
      });

    return () => {
      active = false;
    };
  }, [currentUser?.name, isId]);

  const updateField = (field: keyof StudentProfileForm, value: string) => {
    setForm((previous) => ({ ...previous, [field]: value }));
    setError("");
    setNotice("");
  };

  const handleSave = async (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!form.name.trim() || !form.university.trim() || !form.major.trim() || !form.phone.trim()) {
      setError(isId
        ? "Nama, universitas, program studi, dan telepon wajib diisi."
        : "Name, university, major, and phone are required.");
      return;
    }

    const skills = [...new Set(
      form.skills.split(",").map((skill) => skill.trim()).filter(Boolean)
    )];
    setIsSaving(true);
    setError("");
    setNotice("");
    try {
      await apiJson<{ message: string }>("/profiles/student", "PATCH", {
        name: form.name.trim(),
        university: form.university.trim(),
        major: form.major.trim(),
        nim: form.nim.trim() || null,
        phone: form.phone.trim(),
        bio: form.bio.trim() || null,
        portfolioUrl: form.portfolioUrl.trim() || null,
        skills,
      });
      setCurrentUser((user) => user ? {
        ...user,
        name: form.name.trim(),
        university: form.university.trim(),
        major: form.major.trim(),
        phone: form.phone.trim(),
        portfolioUrl: form.portfolioUrl.trim() || undefined,
        skills,
      } : user);
      setNotice(isId ? "Profil berhasil disimpan." : "Profile saved.");
    } catch (cause) {
      setError(cause instanceof Error
        ? cause.message
        : isId
          ? "Profil tidak dapat disimpan."
          : "Could not save your profile.");
    } finally {
      setIsSaving(false);
    }
  };

  const handleResumeUpload = async (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    if (!file) return;
    setIsUploading(true);
    setError("");
    setNotice("");
    try {
      const result = await apiUpload<{ fileId: string }>("/profiles/student/resume", file);
      setResumeFileId(result.fileId);
      setNotice(isId ? "Resume berhasil diunggah." : "Resume uploaded.");
    } catch (cause) {
      setError(cause instanceof Error
        ? cause.message
        : isId
          ? "Resume tidak dapat diunggah."
          : "Could not upload your resume.");
    } finally {
      setIsUploading(false);
      event.target.value = "";
    }
  };

  const labelClass = "block text-sm font-semibold text-slate-700";
  const inputClass = "mt-2 w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-800 outline-none focus:border-blue-500 focus:ring-4 focus:ring-blue-100";

  return (
    <main className="min-h-screen bg-slate-50 px-4 py-8 sm:px-6 lg:px-8">
      <div className="mx-auto max-w-3xl">
        <button
          type="button"
          onClick={() => setCurrentView("student_dashboard")}
          className="mb-5 inline-flex items-center gap-2 text-sm font-semibold text-slate-600 hover:text-blue-700"
        >
          <ArrowLeft size={17} />
          {isId ? "Kembali ke Dashboard" : "Back to dashboard"}
        </button>

        <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
          <header className="bg-gradient-to-r from-blue-800 to-blue-600 px-6 py-7 text-white sm:px-8">
            <div className="flex items-center gap-3">
              <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-white/15">
                <UserRound size={25} />
              </div>
              <div>
                <p className="text-xs font-semibold uppercase tracking-wider text-blue-100">
                  {isId ? "Akun Mahasiswa" : "Student account"}
                </p>
                <h1 className="mt-1 text-2xl font-extrabold">
                  {isId ? "Profil Saya" : "My Profile"}
                </h1>
              </div>
            </div>
            <p className="mt-3 text-sm leading-6 text-blue-100">
              {isId
                ? "Perbarui informasi pendidikan, keterampilan, dan portofoliomu."
                : "Edit your education, skills, and portfolio information."}
            </p>
          </header>

          <div className="p-5 sm:p-8">
            {isLoading ? (
              <div className="flex items-center gap-2 py-8 text-sm text-slate-500">
                <LoaderCircle size={17} className="animate-spin" />
                {isId ? "Memuat profil..." : "Loading profile..."}
              </div>
            ) : (
              <form onSubmit={handleSave} className="space-y-5">
                <div className="grid gap-5 sm:grid-cols-2">
                  <label className={labelClass}>
                    {isId ? "Nama lengkap" : "Full name"}
                    <input
                      required
                      className={inputClass}
                      value={form.name}
                      onChange={(event) => updateField("name", event.target.value)}
                    />
                  </label>
                  <label className={labelClass}>
                    Email
                    <input
                      readOnly
                      className={`${inputClass} bg-slate-50 text-slate-500`}
                      value={currentUser?.email ?? ""}
                    />
                  </label>
                  <label className={labelClass}>
                    {isId ? "Universitas" : "University"}
                    <input
                      required
                      className={inputClass}
                      value={form.university}
                      onChange={(event) => updateField("university", event.target.value)}
                    />
                  </label>
                  <label className={labelClass}>
                    {isId ? "Program studi" : "Major"}
                    <input
                      required
                      className={inputClass}
                      value={form.major}
                      onChange={(event) => updateField("major", event.target.value)}
                    />
                  </label>
                  <label className={labelClass}>
                    NIM
                    <input
                      className={inputClass}
                      value={form.nim}
                      onChange={(event) => updateField("nim", event.target.value)}
                    />
                  </label>
                  <label className={labelClass}>
                    {isId ? "Nomor telepon" : "Phone"}
                    <input
                      required
                      type="tel"
                      className={inputClass}
                      value={form.phone}
                      onChange={(event) => updateField("phone", event.target.value)}
                    />
                  </label>
                </div>

                <label className={labelClass}>
                  {isId ? "Keterampilan" : "Skills"}
                  <input
                    className={inputClass}
                    value={form.skills}
                    onChange={(event) => updateField("skills", event.target.value)}
                    placeholder={isId ? "Pisahkan dengan koma" : "Comma-separated"}
                  />
                </label>

                <label className={labelClass}>
                  {isId ? "Tentang saya" : "Bio"}
                  <textarea
                    rows={4}
                    className={inputClass}
                    value={form.bio}
                    onChange={(event) => updateField("bio", event.target.value)}
                  />
                </label>

                <label className={labelClass}>
                  {isId ? "URL portofolio" : "Portfolio URL"}
                  <input
                    type="url"
                    className={inputClass}
                    value={form.portfolioUrl}
                    onChange={(event) => updateField("portfolioUrl", event.target.value)}
                    placeholder="https://"
                  />
                </label>

                <div className="rounded-2xl border border-slate-200 p-5">
                  <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div className="flex items-start gap-3">
                      <FileText className="mt-0.5 text-blue-700" size={20} />
                      <div>
                        <h2 className="font-bold text-slate-900">
                          {isId ? "Resume" : "Resume"}
                        </h2>
                        <p className="mt-1 text-sm text-slate-500">
                          {resumeFileId
                            ? (isId ? "Resume tersimpan." : "Resume on file.")
                            : (isId ? "Belum ada resume yang diunggah." : "No resume uploaded yet.")}
                        </p>
                      </div>
                    </div>
                    <label className="inline-flex cursor-pointer items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                      {isUploading
                        ? <LoaderCircle size={16} className="animate-spin" />
                        : <Upload size={16} />}
                      {isId ? "Unggah resume" : "Upload resume"}
                      <input
                        type="file"
                        accept=".pdf,.docx"
                        className="sr-only"
                        disabled={isUploading}
                        onChange={handleResumeUpload}
                      />
                    </label>
                  </div>
                  {resumeFileId && (
                    <a
                      href={`/api/v1/files/${encodeURIComponent(resumeFileId)}`}
                      target="_blank"
                      rel="noreferrer"
                      className="mt-3 inline-block text-sm font-semibold text-blue-700 hover:underline"
                    >
                      {isId ? "Lihat resume" : "View resume"}
                    </a>
                  )}
                </div>

                {error && (
                  <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
                    {error}
                  </p>
                )}
                {notice && (
                  <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-700">
                    {notice}
                  </p>
                )}

                <div className="flex flex-wrap gap-3 border-t border-slate-100 pt-5">
                  <button
                    type="button"
                    onClick={() => setCurrentView("student_dashboard")}
                    className="rounded-xl border border-slate-200 px-5 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                  >
                    {isId ? "Batal" : "Cancel"}
                  </button>
                  <button
                    type="submit"
                    disabled={isSaving || isUploading}
                    className="inline-flex items-center gap-2 rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-60"
                  >
                    {isSaving
                      ? <LoaderCircle size={17} className="animate-spin" />
                      : <Save size={17} />}
                    {isId ? "Simpan profil" : "Save profile"}
                  </button>
                </div>
              </form>
            )}
          </div>
        </section>
      </div>
    </main>
  );
};

export default StudentProfilePage;
