import React, { useMemo, useState } from "react";
import {
  ArrowLeft,
  BriefcaseBusiness,
  CalendarDays,
  CheckCircle2,
  FileText,
  GraduationCap,
  LoaderCircle,
  Mail,
  MessageSquare,
  Phone,
  ShieldX,
  UserRound,
} from "lucide-react";
import { useApp } from "../../context/AppContext";

export const InterviewPage: React.FC = () => {
  const {
    currentUser,
    language,
    userRole,
    applications,
    selectedApplicationId,
    setCurrentView,
    updateApplicationStatus,
    setIsChatOpen,
    setActiveChatRecipient,
  } = useApp();
  const isId = language === "id";
  const [busyAction, setBusyAction] = useState<"interview" | "reject" | null>(null);
  const [error, setError] = useState("");

  const application = useMemo(() => {
    if (!currentUser || userRole !== "company") return null;
    return applications.find((item) =>
      item.id === selectedApplicationId &&
      (item.companyId === currentUser.id ||
        item.companyName === currentUser.companyName ||
        item.companyName === currentUser.name)
    ) ?? null;
  }, [applications, currentUser, selectedApplicationId, userRole]);

  const isActionable =
    application?.status === "submitted" || application?.status === "reviewing";

  const beginInterview = async () => {
    if (!application || !currentUser || !isActionable) return;
    setBusyAction("interview");
    setError("");
    try {
      if (application.status === "submitted") {
        await updateApplicationStatus(application.id, "reviewing");
      }
      setActiveChatRecipient({
        id: application.studentId,
        name: application.studentName,
        email: application.studentEmail,
        role: "student",
      });
      setIsChatOpen(true);
    } catch (cause) {
      setError(cause instanceof Error
        ? cause.message
        : (isId ? "Interview tidak dapat dimulai." : "Could not start the interview."));
    } finally {
      setBusyAction(null);
    }
  };

  const rejectApplication = async () => {
    if (!application || !isActionable) return;
    setBusyAction("reject");
    setError("");
    try {
      await updateApplicationStatus(application.id, "rejected");
    } catch (cause) {
      setError(cause instanceof Error
        ? cause.message
        : (isId ? "Lamaran tidak dapat ditolak." : "Could not reject the application."));
    } finally {
      setBusyAction(null);
    }
  };

  const portfolioUrl = safeWebUrl(application?.portfolioUrl);
  const linkedinUrl = safeWebUrl(application?.linkedinUrl);

  if (!application) {
    return (
      <main className="min-h-[60vh] bg-slate-50 px-4 py-12">
        <div className="mx-auto max-w-2xl rounded-3xl border border-slate-200 bg-white p-8 text-center shadow-sm">
          <h1 className="text-xl font-bold text-slate-900">
            {isId ? "Lamaran tidak ditemukan" : "Application not found"}
          </h1>
          <p className="mt-2 text-sm text-slate-500">
            {isId
              ? "Pilih lamaran dari halaman kandidat perusahaan."
              : "Select an application from the company candidates page."}
          </p>
          <button
            type="button"
            onClick={() => setCurrentView("candidate_profile")}
            className="mt-5 rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800"
          >
            {isId ? "Kembali ke Kandidat" : "Back to Candidates"}
          </button>
        </div>
      </main>
    );
  }

  const statusLabel = application.status === "reviewing"
    ? (isId ? "Sedang ditinjau" : "Under review")
    : application.status === "submitted"
      ? (isId ? "Baru masuk" : "New application")
      : application.status === "rejected"
        ? (isId ? "Ditolak" : "Rejected")
        : application.status;

  return (
    <main className="min-h-screen bg-slate-50 px-4 py-8 sm:px-6 lg:px-8">
      <div className="mx-auto max-w-4xl space-y-5">
        <button
          type="button"
          onClick={() => setCurrentView("candidate_profile")}
          className="inline-flex items-center gap-2 text-sm font-semibold text-slate-600 hover:text-blue-700"
        >
          <ArrowLeft size={17} />
          {isId ? "Kembali ke Detail Lamaran" : "Back to Application Details"}
        </button>

        <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
          <header className="bg-gradient-to-r from-blue-800 to-indigo-700 px-6 py-7 text-white sm:px-8">
            <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
              <div className="flex items-start gap-4">
                <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-white/15">
                  <UserRound size={28} />
                </div>
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wider text-blue-100">
                    {isId ? "Interview Kandidat" : "Candidate Interview"}
                  </p>
                  <h1 className="mt-1 text-2xl font-extrabold sm:text-3xl">
                    {application.studentName}
                  </h1>
                  <p className="mt-1 text-sm text-blue-100">
                    {application.studentMajor || (isId ? "Mahasiswa" : "Student")}
                    {application.studentUniversity
                      ? ` · ${application.studentUniversity}`
                      : ""}
                  </p>
                </div>
              </div>
              <span className="w-fit rounded-full bg-white/15 px-3 py-1.5 text-xs font-bold text-white">
                {statusLabel}
              </span>
            </div>
          </header>

          <div className="space-y-6 p-5 sm:p-8">
            <section>
              <h2 className="text-lg font-bold text-slate-900">
                {isId ? "Detail Kandidat" : "Applicant Details"}
              </h2>
              <div className="mt-4 grid gap-4 sm:grid-cols-2">
                <InfoItem icon={<BriefcaseBusiness size={17} />} label={isId ? "Proyek" : "Project"} value={application.projectTitle} />
                <InfoItem icon={<GraduationCap size={17} />} label={isId ? "Universitas" : "University"} value={application.studentUniversity} />
                <InfoItem icon={<UserRound size={17} />} label={isId ? "Program studi" : "Major"} value={application.studentMajor} />
                <InfoItem icon={<Mail size={17} />} label="Email" value={application.studentEmail} />
                <InfoItem icon={<Phone size={17} />} label={isId ? "Telepon" : "Phone"} value={application.phone} />
                <InfoItem
                  icon={<CalendarDays size={17} />}
                  label={isId ? "Tanggal melamar" : "Applied on"}
                  value={new Date(application.submittedAt).toLocaleDateString(
                    isId ? "id-ID" : "en-US",
                    { day: "numeric", month: "long", year: "numeric" }
                  )}
                />
              </div>
            </section>

            <section className="space-y-4 rounded-2xl border border-slate-200 p-5">
              <DetailBlock
                title={isId ? "Motivasi" : "Motivation"}
                content={application.motivation}
              />
              <DetailBlock
                title={isId ? "Pengalaman relevan" : "Relevant experience"}
                content={application.relevantExperience}
              />
              {portfolioUrl && (
                <DetailBlock
                  title={isId ? "Portofolio" : "Portfolio"}
                  content={
                    <a
                      href={portfolioUrl}
                      target="_blank"
                      rel="noreferrer"
                      className="break-all font-semibold text-blue-700 underline"
                    >
                      {portfolioUrl}
                    </a>
                  }
                />
              )}
              {linkedinUrl && (
                <DetailBlock
                  title="LinkedIn"
                  content={
                    <a
                      href={linkedinUrl}
                      target="_blank"
                      rel="noreferrer"
                      className="break-all font-semibold text-blue-700 underline"
                    >
                      {linkedinUrl}
                    </a>
                  }
                />
              )}
            </section>

            {application.deliverables.length > 0 && (
              <section className="rounded-2xl border border-slate-200 p-5">
                <h2 className="font-bold text-slate-900">
                  {isId ? "Hasil kerja" : "Deliverables"}
                </h2>
                <div className="mt-3 space-y-2">
                  {application.deliverables.map((item) => (
                    <div key={`${item.title}-${item.submittedAt}`} className="flex items-center gap-2 text-sm text-slate-700">
                      <FileText size={16} className="shrink-0 text-blue-700" />
                      {item.fileUrl ? (
                        <a href={item.fileUrl} target="_blank" rel="noreferrer" className="font-medium text-blue-700 hover:underline">
                          {item.title}
                        </a>
                      ) : item.title}
                    </div>
                  ))}
                </div>
              </section>
            )}

            {error && (
              <p role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
                {error}
              </p>
            )}

            {application.status === "rejected" && (
              <p className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">
                {isId ? "Lamaran ini telah ditolak." : "This application has been rejected."}
              </p>
            )}

            {isActionable && (
              <div className="flex flex-col justify-between gap-3 border-t border-slate-100 pt-5 sm:flex-row">
                <button
                  type="button"
                  onClick={() => void rejectApplication()}
                  disabled={busyAction !== null}
                  className="inline-flex items-center justify-center gap-2 rounded-xl border border-rose-200 px-5 py-3 text-sm font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-60"
                >
                  {busyAction === "reject"
                    ? <LoaderCircle size={17} className="animate-spin" />
                    : <ShieldX size={17} />}
                  {isId ? "Tolak Lamaran" : "Reject Application"}
                </button>
                <button
                  type="button"
                  onClick={() => void beginInterview()}
                  disabled={busyAction !== null}
                  className="inline-flex items-center justify-center gap-2 rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800 disabled:opacity-60"
                >
                  {busyAction === "interview"
                    ? <LoaderCircle size={17} className="animate-spin" />
                    : application.status === "reviewing"
                      ? <MessageSquare size={17} />
                      : <CheckCircle2 size={17} />}
                  {busyAction === "interview"
                    ? (isId ? "Membuka..." : "Opening...")
                    : application.status === "reviewing"
                      ? (isId ? "Lanjutkan Interview" : "Continue Interview")
                      : (isId ? "Lakukan Interview" : "Conduct Interview")}
                </button>
              </div>
            )}
          </div>
        </section>
      </div>
    </main>
  );
};

const InfoItem: React.FC<{
  icon: React.ReactNode;
  label: string;
  value: string;
}> = ({ icon, label, value }) => (
  <div className="flex items-start gap-3 rounded-xl bg-slate-50 p-4">
    <span className="mt-0.5 text-blue-700">{icon}</span>
    <div className="min-w-0">
      <p className="text-xs font-semibold uppercase tracking-wide text-slate-400">{label}</p>
      <p className="mt-1 break-words text-sm font-medium text-slate-800">{value || "—"}</p>
    </div>
  </div>
);

const DetailBlock: React.FC<{
  title: string;
  content: React.ReactNode;
}> = ({ title, content }) => (
  <div>
    <h3 className="text-xs font-semibold uppercase tracking-wide text-slate-500">{title}</h3>
    <div className="mt-2 whitespace-pre-wrap text-sm leading-6 text-slate-700">
      {content || "—"}
    </div>
  </div>
);

export default InterviewPage;

function safeWebUrl(value?: string): string | null {
  if (!value) return null;
  try {
    const url = new URL(value);
    return url.protocol === "https:" || url.protocol === "http:"
      ? url.href
      : null;
  } catch {
    return null;
  }
}
