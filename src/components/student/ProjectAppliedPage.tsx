import React, { useMemo } from "react";
import {
  ArrowRight,
  BriefcaseBusiness,
  CalendarDays,
  CheckCircle2,
  ClipboardList,
  Eye,
} from "lucide-react";
import { useApp } from "../../context/AppContext";

const ProjectAppliedPage: React.FC = () => {
  const {
    currentUser,
    language,
    applications,
    applicationsLoading,
    applicationsError,
    selectedApplicationId,
    setCurrentView,
    setSelectedApplicationId,
  } = useApp();

  const isId = language === "id";
  const myApplications = useMemo(() => {
    if (!currentUser) return [];

    return applications
      .filter((application) => application.studentId === currentUser.id)
      .sort(
        (left, right) =>
          new Date(right.submittedAt).getTime() -
          new Date(left.submittedAt).getTime()
      );
  }, [applications, currentUser]);

  const statusLabels = isId
    ? {
        submitted: "Terkirim",
        reviewing: "Sedang ditinjau",
        accepted: "Diterima",
        rejected: "Ditolak",
        completed: "Selesai",
      }
    : {
        submitted: "Submitted",
        reviewing: "Under review",
        accepted: "Accepted",
        rejected: "Rejected",
        completed: "Completed",
      };

  const statusClasses: Record<string, string> = {
    submitted: "bg-blue-50 text-blue-700",
    reviewing: "bg-amber-50 text-amber-700",
    accepted: "bg-emerald-50 text-emerald-700",
    rejected: "bg-rose-50 text-rose-700",
    completed: "bg-violet-50 text-violet-700",
  };

  const latestApplication =
    myApplications.find(
      (application) => application.id === selectedApplicationId
    ) ?? myApplications[0];

  const formatDate = (date: string) =>
    new Date(date).toLocaleDateString(isId ? "id-ID" : "en-US", {
      day: "numeric",
      month: "long",
      year: "numeric",
    });

  return (
    <main className="min-h-screen bg-slate-50 px-4 py-10 sm:px-6 lg:px-8">
      <div className="mx-auto max-w-5xl">
        <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
          <div className="bg-gradient-to-r from-blue-800 to-blue-600 px-6 py-8 text-white sm:px-9">
            <div className="flex items-start gap-4">
              <div className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-white/15">
                <CheckCircle2 size={30} />
              </div>
              <div>
                <p className="text-xs font-semibold uppercase tracking-[0.16em] text-blue-100">
                  InternSpace
                </p>
                <h1 className="mt-1 text-2xl font-extrabold sm:text-3xl">
                  {isId ? "Proyek yang Dilamar" : "Project Applied"}
                </h1>
                <p className="mt-2 max-w-2xl text-sm leading-6 text-blue-100">
                  {isId
                    ? "Lamaranmu sudah terkirim. Pantau status dan detail proyek yang kamu lamar di halaman ini."
                    : "Your application has been sent. Track its status and review your applied projects here."}
                </p>
              </div>
            </div>
          </div>

          <div className="p-5 sm:p-8">
            {applicationsLoading ? (
              <p className="rounded-xl bg-slate-50 p-5 text-sm text-slate-600">
                {isId ? "Memuat lamaran..." : "Loading applications..."}
              </p>
            ) : applicationsError ? (
              <p
                role="alert"
                className="rounded-xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-700"
              >
                {applicationsError}
              </p>
            ) : myApplications.length === 0 ? (
              <div className="rounded-2xl border border-dashed border-slate-300 p-8 text-center">
                <ClipboardList className="mx-auto text-slate-400" size={30} />
                <h2 className="mt-3 font-bold text-slate-900">
                  {isId ? "Belum ada proyek yang dilamar" : "No applied projects yet"}
                </h2>
                <p className="mt-2 text-sm text-slate-500">
                  {isId
                    ? "Pilih proyek yang sesuai dan kirim lamaran pertamamu."
                    : "Find a project that fits and submit your first application."}
                </p>
                <button
                  type="button"
                  onClick={() => setCurrentView("projects_list")}
                  className="mt-5 inline-flex items-center gap-2 rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800"
                >
                  {isId ? "Jelajahi Proyek" : "Explore Projects"}
                  <ArrowRight size={16} />
                </button>
              </div>
            ) : (
              <>
                {latestApplication && (
                  <div className="mb-6 rounded-2xl border border-emerald-200 bg-emerald-50 p-5 sm:p-6">
                    <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
                      <div className="flex items-start gap-3">
                        <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white text-emerald-700">
                          <CheckCircle2 size={23} />
                        </div>
                        <div>
                          <p className="text-xs font-bold uppercase tracking-wide text-emerald-800">
                            {isId ? "Lamaran berhasil dikirim" : "Application submitted"}
                          </p>
                          <h2 className="mt-1 text-lg font-extrabold text-slate-900">
                            {latestApplication.projectTitle}
                          </h2>
                          <p className="mt-1 text-sm text-slate-600">
                            {latestApplication.companyName}
                          </p>
                        </div>
                      </div>
                      <span
                        className={`w-fit rounded-full px-3 py-1.5 text-xs font-bold ${
                          statusClasses[latestApplication.status] ??
                          "bg-slate-100 text-slate-700"
                        }`}
                      >
                        {statusLabels[latestApplication.status] ??
                          latestApplication.status}
                      </span>
                    </div>
                    <div className="mt-4 flex items-center gap-2 text-xs text-slate-500">
                      <CalendarDays size={15} />
                      {isId ? "Dikirim pada" : "Submitted on"}{" "}
                      {formatDate(latestApplication.submittedAt)}
                    </div>
                  </div>
                )}

                <div className="mb-4 flex items-center justify-between gap-3">
                  <div>
                    <h2 className="text-lg font-bold text-slate-900">
                      {isId ? "Semua proyek yang dilamar" : "All applied projects"}
                    </h2>
                    <p className="mt-1 text-sm text-slate-500">
                      {isId
                        ? `${myApplications.length} lamaran tersimpan di akunmu`
                        : `${myApplications.length} applications in your account`}
                    </p>
                  </div>
                </div>

                <div className="space-y-3">
                  {myApplications.map((application) => (
                    <article
                      key={application.id}
                      className="flex flex-col justify-between gap-4 rounded-2xl border border-slate-200 bg-white p-5 sm:flex-row sm:items-center"
                    >
                      <div className="flex min-w-0 items-start gap-3">
                        <div className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-blue-50 text-blue-700">
                          <BriefcaseBusiness size={21} />
                        </div>
                        <div className="min-w-0">
                          <h3 className="font-bold text-slate-900">
                            {application.projectTitle}
                          </h3>
                          <p className="mt-1 text-sm text-slate-500">
                            {application.companyName}
                          </p>
                          <p className="mt-2 text-xs text-slate-400">
                            {isId ? "Dikirim" : "Submitted"}{" "}
                            {formatDate(application.submittedAt)}
                          </p>
                        </div>
                      </div>

                      <div className="flex flex-wrap items-center gap-3 sm:shrink-0">
                        <span
                          className={`rounded-full px-3 py-1.5 text-xs font-semibold ${
                            statusClasses[application.status] ??
                            "bg-slate-100 text-slate-700"
                          }`}
                        >
                          {statusLabels[application.status] ??
                            application.status}
                        </span>
                        <button
                          type="button"
                          onClick={() => {
                            setSelectedApplicationId(application.id);
                            setCurrentView("student_dashboard");
                          }}
                          className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                        >
                          <Eye size={16} />
                          {isId ? "Lihat di Dashboard" : "View in Dashboard"}
                        </button>
                      </div>
                    </article>
                  ))}
                </div>
              </>
            )}

            {myApplications.length > 0 && (
              <div className="mt-7 flex flex-wrap gap-3 border-t border-slate-100 pt-6">
                <button
                  type="button"
                  onClick={() => setCurrentView("student_dashboard")}
                  className="rounded-xl border border-slate-200 px-5 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                >
                  {isId ? "Kembali ke Dashboard" : "Back to Dashboard"}
                </button>
                <button
                  type="button"
                  onClick={() => setCurrentView("projects_list")}
                  className="inline-flex items-center gap-2 rounded-xl bg-blue-700 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-800"
                >
                  {isId ? "Jelajahi Proyek Lain" : "Explore More Projects"}
                  <ArrowRight size={16} />
                </button>
              </div>
            )}
          </div>
        </section>
      </div>
    </main>
  );
};

export default ProjectAppliedPage;
