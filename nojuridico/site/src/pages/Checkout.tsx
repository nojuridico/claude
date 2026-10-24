import { useState, useEffect, useRef } from "react";
import { useSearchParams, useNavigate } from "react-router-dom";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Check, CreditCard, QrCode, ArrowLeft, Loader2, Shield, Building2, User, Copy, CheckCircle2 } from "lucide-react";

const API_URL = import.meta.env.VITE_API_URL || "http://localhost:8000/api";

interface Plano {
  id: number;
  nome: string;
  valor: string;
  duracao: number;
  recursos: string[];
}

const maskCNPJ = (value: string) =>
  value.replace(/\D/g, "").slice(0, 14)
    .replace(/(\d{2})(\d)/, "$1.$2")
    .replace(/(\d{3})(\d)/, "$1.$2")
    .replace(/(\d{3})(\d)/, "$1/$2")
    .replace(/(\d{4})(\d)/, "$1-$2");

const maskCPF = (value: string) =>
  value.replace(/\D/g, "").slice(0, 11)
    .replace(/(\d{3})(\d)/, "$1.$2")
    .replace(/(\d{3})(\d)/, "$1.$2")
    .replace(/(\d{3})(\d)/, "$1-$2");

const maskTelefone = (value: string) => {
  const digits = value.replace(/\D/g, "").slice(0, 11);
  if (digits.length <= 10) return digits.replace(/(\d{2})(\d)/, "($1) $2").replace(/(\d{4})(\d)/, "$1-$2");
  return digits.replace(/(\d{2})(\d)/, "($1) $2").replace(/(\d{5})(\d)/, "$1-$2");
};

const maskCEP = (value: string) =>
  value.replace(/\D/g, "").slice(0, 8).replace(/(\d{5})(\d)/, "$1-$2");

const Checkout = () => {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const planoId = searchParams.get("plano");

  const [plano, setPlano] = useState<Plano | null>(null);
  const [planos, setPlanos] = useState<Plano[]>([]);
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [tipoPessoa, setTipoPessoa] = useState<"PJ" | "PF">("PJ");
  const [formaPagamento, setFormaPagamento] = useState<"cartao" | "pix">("cartao");
  const [pixData, setPixData] = useState<{ qr_code: string; qr_code_base64: string } | null>(null);
  const [copiado, setCopiado] = useState(false);
  const [success, setSuccess] = useState(false);
  const [referencia, setReferencia] = useState<string | null>(null);
  const pollingRef = useRef<ReturnType<typeof setInterval> | null>(null);

  // Polling para verificar status do pagamento PIX
  useEffect(() => {
    if (!pixData || !referencia) return;

    const poll = async () => {
      try {
        const res = await fetch(`${API_URL}/checkout/status/${referencia}`);
        if (!res.ok) return;
        const data = await res.json();
        if (data.status === "aprovado") {
          if (pollingRef.current) clearInterval(pollingRef.current);
          setSuccess(true);
        }
      } catch {}
    };

    pollingRef.current = setInterval(poll, 5000);
    // Primeira consulta imediata após 3s
    const firstPoll = setTimeout(poll, 3000);

    return () => {
      if (pollingRef.current) clearInterval(pollingRef.current);
      clearTimeout(firstPoll);
    };
  }, [pixData, referencia]);

  const [form, setForm] = useState({
    // PJ
    razao_social: "",
    nome_fantasia: "",
    cnpj: "",
    // PF
    nome_completo: "",
    cpf: "",
    // Comum
    email: "",
    telefone: "",
    cep: "",
    logradouro: "",
    bairro: "",
    cidade: "",
    numero: "",
    uf: "",
    // Usuário
    usuario_nome: "",
    usuario_email: "",
    usuario_senha: "",
  });

  useEffect(() => {
    loadPlanos();
  }, []);

  const loadPlanos = async () => {
    try {
      const res = await fetch(`${API_URL}/planos`);
      const data: Plano[] = await res.json();
      setPlanos(data);
      if (planoId) {
        const found = data.find((p) => p.id === Number(planoId));
        if (found) setPlano(found);
        else if (data.length > 0) setPlano(data[0]);
        else setError("Nenhum plano disponível.");
      } else if (data.length > 0) {
        setPlano(data[0]);
      }
    } catch {
      setError("Erro ao carregar planos.");
    } finally {
      setLoading(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!plano) return;

    setError("");
    setSubmitting(true);

    try {
      const payload = {
        plano_id: plano.id,
        tipo_pessoa: tipoPessoa,
        razao_social: tipoPessoa === "PJ" ? form.razao_social : undefined,
        cnpj: tipoPessoa === "PJ" ? form.cnpj : undefined,
        nome_fantasia: tipoPessoa === "PJ" ? form.nome_fantasia : undefined,
        nome_completo: tipoPessoa === "PF" ? form.nome_completo : undefined,
        cpf: tipoPessoa === "PF" ? form.cpf : undefined,
        email: form.email,
        telefone: form.telefone,
        cep: form.cep,
        logradouro: form.logradouro,
        bairro: form.bairro,
        cidade: form.cidade,
        numero: form.numero,
        uf: form.uf,
        usuario_nome: form.usuario_nome,
        usuario_email: form.usuario_email,
        usuario_senha: form.usuario_senha,
        forma_pagamento: formaPagamento,
      };

      const res = await fetch(`${API_URL}/checkout`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });

      const data = await res.json();

      if (!res.ok) {
        setError(data.message || "Erro ao processar checkout.");
        return;
      }

      if (data.tipo === "pix") {
        setReferencia(data.referencia);
        setPixData({
          qr_code: data.qr_code,
          qr_code_base64: data.qr_code_base64,
        });
      } else if (data.tipo === "cartao" && data.init_point) {
        window.location.href = data.init_point;
      }
    } catch {
      setError("Erro de conexão. Tente novamente.");
    } finally {
      setSubmitting(false);
    }
  };

  const copiarPix = () => {
    if (pixData?.qr_code) {
      navigator.clipboard.writeText(pixData.qr_code);
      setCopiado(true);
      setTimeout(() => setCopiado(false), 3000);
    }
  };

  const fetchCEP = async (cep: string) => {
    const clean = cep.replace(/\D/g, "");
    if (clean.length !== 8) return;
    try {
      const res = await fetch(`${API_URL}/proxy/cep/${clean}`);
      if (!res.ok) return;
      const data = await res.json();
      if (data.erro) return;
      setForm((prev) => ({
        ...prev,
        logradouro: data.logradouro || prev.logradouro,
        bairro: data.bairro || prev.bairro,
        cidade: data.localidade || prev.cidade,
        uf: data.uf || prev.uf,
      }));
    } catch {}
  };

  if (loading) {
    return (
      <div className="min-h-screen bg-gradient-to-b from-[#0A05A1]/5 to-white flex items-center justify-center">
        <Loader2 className="w-8 h-8 animate-spin text-[#0A05A1]" />
      </div>
    );
  }

  if (pixData) {
    // Pagamento PIX aprovado
    if (success) {
      return (
        <div className="min-h-screen bg-gradient-to-b from-[#0A05A1]/5 to-white flex items-center justify-center p-4">
          <div className="bg-white rounded-3xl shadow-2xl border border-green-200 p-8 md:p-12 max-w-lg w-full text-center">
            <div className="w-20 h-20 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-6">
              <CheckCircle2 className="w-10 h-10 text-green-500" />
            </div>
            <h2 className="text-2xl font-bold text-gray-900 mb-2">Pagamento Aprovado!</h2>
            <p className="text-gray-500 mb-8">Sua conta foi ativada com sucesso. Você já pode acessar a plataforma.</p>
            <div className="flex flex-col gap-3">
              <Button
                onClick={() => window.location.href = import.meta.env.VITE_APP_URL || "http://localhost:3000"}
                className="w-full bg-[#0A05A1] hover:bg-[#0A05A1]/90 text-white"
                size="lg"
              >
                Acessar Plataforma
              </Button>
              <Button variant="outline" onClick={() => navigate("/")} size="lg">
                <ArrowLeft className="w-4 h-4 mr-2" /> Voltar ao site
              </Button>
            </div>
          </div>
        </div>
      );
    }

    return (
      <div className="min-h-screen bg-gradient-to-b from-[#0A05A1]/5 to-white flex items-center justify-center p-4">
        <div className="bg-white rounded-3xl shadow-2xl border border-gray-100 p-8 md:p-12 max-w-lg w-full text-center">
          <div className="w-16 h-16 bg-[#0A05A1]/10 rounded-2xl flex items-center justify-center mx-auto mb-6">
            <QrCode className="w-8 h-8 text-[#0A05A1]" />
          </div>
          <h2 className="text-2xl font-bold text-gray-900 mb-2">Pagamento via PIX</h2>
          <p className="text-gray-500 mb-6">Escaneie o QR Code ou copie o código para pagar</p>

          {plano && (
            <div className="bg-[#0A05A1]/5 rounded-xl p-4 mb-6">
              <p className="text-sm text-gray-600">Plano <strong>{plano.nome}</strong></p>
              <p className="text-3xl font-bold text-[#0A05A1] mt-1">
                R$ {parseFloat(plano.valor).toLocaleString("pt-BR", { minimumFractionDigits: 2 })}
              </p>
            </div>
          )}

          {pixData.qr_code_base64 && (
            <div className="bg-white border-2 border-gray-100 rounded-2xl p-6 mb-6 inline-block">
              <img
                src={`data:image/png;base64,${pixData.qr_code_base64}`}
                alt="QR Code PIX"
                className="w-48 h-48 mx-auto"
              />
            </div>
          )}

          <div className="space-y-3">
            <Button
              onClick={copiarPix}
              className="w-full bg-[#0A05A1] hover:bg-[#0A05A1]/90 text-white"
              size="lg"
            >
              {copiado ? (
                <><CheckCircle2 className="w-4 h-4 mr-2" /> Copiado!</>
              ) : (
                <><Copy className="w-4 h-4 mr-2" /> Copiar código PIX</>
              )}
            </Button>
            <div className="flex items-center justify-center gap-2 text-xs text-gray-400 pt-2">
              <Loader2 className="w-3 h-3 animate-spin" />
              Aguardando confirmação do pagamento...
            </div>
          </div>
        </div>
      </div>
    );
  }

  if (!plano) {
    return (
      <div className="min-h-screen bg-gradient-to-b from-[#0A05A1]/5 to-white flex items-center justify-center p-4">
        <div className="text-center">
          <h2 className="text-2xl font-bold text-gray-900 mb-4">Nenhum plano disponível</h2>
          <p className="text-gray-500 mb-6">Não há planos disponíveis no momento.</p>
          <Button onClick={() => navigate("/")} variant="outline">
            <ArrowLeft className="w-4 h-4 mr-2" /> Voltar para o site
          </Button>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-gradient-to-b from-[#0A05A1]/5 to-white">
      {/* Header */}
      <div className="bg-[#0A05A1] text-white py-4">
        <div className="container mx-auto px-4 flex items-center justify-between">
          <button onClick={() => navigate("/")} className="flex items-center gap-2 text-white/80 hover:text-white transition-colors text-sm">
            <ArrowLeft className="w-4 h-4" /> Voltar ao site
          </button>
          <div className="flex items-center gap-2">
            <Shield className="w-4 h-4 text-white/60" />
            <span className="text-xs text-white/60">Pagamento seguro</span>
          </div>
        </div>
      </div>

      <div className="container mx-auto px-4 py-8 md:py-12">
        <div className="max-w-5xl mx-auto grid lg:grid-cols-5 gap-8">
          {/* Resumo do Plano */}
          <div className="lg:col-span-2 order-2 lg:order-1">
            <div className="bg-white rounded-2xl shadow-lg border border-gray-100 p-6 lg:sticky lg:top-8">
              <h3 className="text-xs font-bold text-[#0A05A1] uppercase tracking-widest mb-4">Resumo do pedido</h3>

              {/* Seletor de plano */}
              {planos.length > 1 && (
                <div className="mb-4">
                  <label className="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-2 block">Alterar plano</label>
                  <div className="space-y-2">
                    {planos.map((p) => (
                      <button
                        key={p.id}
                        type="button"
                        onClick={() => setPlano(p)}
                        className={`w-full text-left px-4 py-3 rounded-xl border-2 transition-all ${
                          plano.id === p.id
                            ? "border-[#0A05A1] bg-[#0A05A1]/5"
                            : "border-gray-100 hover:border-gray-200"
                        }`}
                      >
                        <div className="flex items-center justify-between">
                          <span className={`text-sm font-bold ${plano.id === p.id ? "text-[#0A05A1]" : "text-gray-700"}`}>
                            {p.nome}
                          </span>
                          <span className={`text-sm font-bold ${plano.id === p.id ? "text-[#0A05A1]" : "text-gray-500"}`}>
                            R$ {parseFloat(p.valor).toLocaleString("pt-BR", { minimumFractionDigits: 2 })}
                          </span>
                        </div>
                        <p className="text-[11px] text-gray-400 mt-0.5">{p.duracao} dias • {p.recursos.length} recursos</p>
                      </button>
                    ))}
                  </div>
                </div>
              )}

              <div className="border-b border-gray-100 pb-4 mb-4">
                <h4 className="text-xl font-bold text-gray-900">{plano.nome}</h4>
                <p className="text-sm text-gray-500">{plano.duracao} dias de acesso</p>
              </div>

              <ul className="space-y-2 mb-6">
                {plano.recursos.map((r, i) => (
                  <li key={i} className="flex items-start gap-2 text-sm text-gray-600">
                    <Check className="w-4 h-4 text-green-500 flex-shrink-0 mt-0.5" />
                    {r}
                  </li>
                ))}
              </ul>

              <div className="bg-[#0A05A1]/5 rounded-xl p-4">
                <div className="flex justify-between items-center">
                  <span className="text-sm text-gray-600">Total</span>
                  <span className="text-2xl font-bold text-[#0A05A1]">
                    R$ {parseFloat(plano.valor).toLocaleString("pt-BR", { minimumFractionDigits: 2 })}
                  </span>
                </div>
              </div>
            </div>
          </div>

          {/* Formulário */}
          <div className="lg:col-span-3 order-1 lg:order-2">
            <form onSubmit={handleSubmit} className="space-y-6">
              <div className="bg-white rounded-2xl shadow-lg border border-gray-100 p-6 md:p-8">
                <h2 className="text-lg font-bold text-gray-900 mb-6">Dados do contratante</h2>

                {/* Tipo Pessoa */}
                <div className="flex gap-3 mb-6">
                  <button
                    type="button"
                    onClick={() => setTipoPessoa("PJ")}
                    className={`flex-1 flex items-center justify-center gap-2 px-4 py-3 rounded-xl border-2 font-bold text-sm transition-all ${
                      tipoPessoa === "PJ"
                        ? "border-[#0A05A1] bg-[#0A05A1]/5 text-[#0A05A1]"
                        : "border-gray-200 text-gray-400 hover:border-gray-300"
                    }`}
                  >
                    <Building2 className="w-4 h-4" /> Pessoa Jurídica
                  </button>
                  <button
                    type="button"
                    onClick={() => setTipoPessoa("PF")}
                    className={`flex-1 flex items-center justify-center gap-2 px-4 py-3 rounded-xl border-2 font-bold text-sm transition-all ${
                      tipoPessoa === "PF"
                        ? "border-[#0A05A1] bg-[#0A05A1]/5 text-[#0A05A1]"
                        : "border-gray-200 text-gray-400 hover:border-gray-300"
                    }`}
                  >
                    <User className="w-4 h-4" /> Pessoa Física
                  </button>
                </div>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                  {tipoPessoa === "PJ" ? (
                    <>
                      <div className="space-y-2">
                        <Label className="text-xs font-bold text-gray-500 uppercase">CNPJ *</Label>
                        <Input
                          required
                          placeholder="00.000.000/0000-00"
                          className="font-mono"
                          value={form.cnpj}
                          onChange={(e) => setForm({ ...form, cnpj: maskCNPJ(e.target.value) })}
                        />
                      </div>
                      <div className="space-y-2">
                        <Label className="text-xs font-bold text-gray-500 uppercase">Razão Social *</Label>
                        <Input
                          required
                          placeholder="Razão Social"
                          value={form.razao_social}
                          onChange={(e) => setForm({ ...form, razao_social: e.target.value })}
                        />
                      </div>
                      <div className="space-y-2 md:col-span-2">
                        <Label className="text-xs font-bold text-gray-500 uppercase">Nome Fantasia</Label>
                        <Input
                          placeholder="Nome comercial (opcional)"
                          value={form.nome_fantasia}
                          onChange={(e) => setForm({ ...form, nome_fantasia: e.target.value })}
                        />
                      </div>
                    </>
                  ) : (
                    <>
                      <div className="space-y-2">
                        <Label className="text-xs font-bold text-gray-500 uppercase">CPF *</Label>
                        <Input
                          required
                          placeholder="000.000.000-00"
                          className="font-mono"
                          value={form.cpf}
                          onChange={(e) => setForm({ ...form, cpf: maskCPF(e.target.value) })}
                        />
                      </div>
                      <div className="space-y-2">
                        <Label className="text-xs font-bold text-gray-500 uppercase">Nome Completo *</Label>
                        <Input
                          required
                          placeholder="Seu nome completo"
                          value={form.nome_completo}
                          onChange={(e) => setForm({ ...form, nome_completo: e.target.value })}
                        />
                      </div>
                    </>
                  )}

                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">E-mail *</Label>
                    <Input
                      type="email"
                      required
                      placeholder="contato@empresa.com.br"
                      value={form.email}
                      onChange={(e) => setForm({ ...form, email: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Telefone</Label>
                    <Input
                      placeholder="(00) 00000-0000"
                      value={form.telefone}
                      onChange={(e) => setForm({ ...form, telefone: maskTelefone(e.target.value) })}
                    />
                  </div>
                </div>

                {/* Endereço */}
                <h3 className="text-sm font-bold text-gray-700 mt-6 mb-4">Endereço</h3>
                <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">CEP</Label>
                    <Input
                      placeholder="00000-000"
                      value={form.cep}
                      onChange={(e) => {
                        const masked = maskCEP(e.target.value);
                        setForm({ ...form, cep: masked });
                        if (masked.replace(/\D/g, "").length === 8) fetchCEP(masked);
                      }}
                    />
                  </div>
                  <div className="col-span-2 space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Logradouro</Label>
                    <Input
                      placeholder="Rua, Avenida..."
                      value={form.logradouro}
                      onChange={(e) => setForm({ ...form, logradouro: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Número</Label>
                    <Input
                      placeholder="123"
                      value={form.numero}
                      onChange={(e) => setForm({ ...form, numero: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Bairro</Label>
                    <Input
                      placeholder="Centro"
                      value={form.bairro}
                      onChange={(e) => setForm({ ...form, bairro: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Cidade</Label>
                    <Input
                      placeholder="São Paulo"
                      value={form.cidade}
                      onChange={(e) => setForm({ ...form, cidade: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">UF</Label>
                    <Input
                      maxLength={2}
                      placeholder="SP"
                      className="uppercase"
                      value={form.uf}
                      onChange={(e) => setForm({ ...form, uf: e.target.value.toUpperCase() })}
                    />
                  </div>
                </div>
              </div>

              {/* Dados de Acesso */}
              <div className="bg-white rounded-2xl shadow-lg border border-gray-100 p-6 md:p-8">
                <h2 className="text-lg font-bold text-gray-900 mb-6">Dados de acesso</h2>
                <p className="text-sm text-gray-500 mb-4">Crie as credenciais do administrador da conta.</p>

                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                  <div className="space-y-2 md:col-span-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Nome *</Label>
                    <Input
                      required
                      placeholder="Seu nome"
                      value={form.usuario_nome}
                      onChange={(e) => setForm({ ...form, usuario_nome: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">E-mail de login *</Label>
                    <Input
                      type="email"
                      required
                      placeholder="seu@email.com"
                      value={form.usuario_email}
                      onChange={(e) => setForm({ ...form, usuario_email: e.target.value })}
                    />
                  </div>
                  <div className="space-y-2">
                    <Label className="text-xs font-bold text-gray-500 uppercase">Senha *</Label>
                    <Input
                      type="password"
                      required
                      minLength={6}
                      placeholder="Mínimo 6 caracteres"
                      value={form.usuario_senha}
                      onChange={(e) => setForm({ ...form, usuario_senha: e.target.value })}
                    />
                  </div>
                </div>
              </div>

              {/* Forma de Pagamento */}
              <div className="bg-white rounded-2xl shadow-lg border border-gray-100 p-6 md:p-8">
                <h2 className="text-lg font-bold text-gray-900 mb-6">Forma de pagamento</h2>

                <Tabs value={formaPagamento} onValueChange={(v) => setFormaPagamento(v as "cartao" | "pix")}>
                  <TabsList className="grid w-full grid-cols-2 mb-6">
                    <TabsTrigger value="cartao" className="flex items-center gap-2">
                      <CreditCard className="w-4 h-4" /> Cartão de Crédito
                    </TabsTrigger>
                    <TabsTrigger value="pix" className="flex items-center gap-2">
                      <QrCode className="w-4 h-4" /> PIX
                    </TabsTrigger>
                  </TabsList>
                  <TabsContent value="cartao">
                    <div className="bg-[#0A05A1]/5 rounded-xl p-4 text-sm text-gray-600">
                      <p className="flex items-center gap-2">
                        <Shield className="w-4 h-4 text-[#0A05A1]" />
                        Você será redirecionado para o ambiente seguro do Mercado Pago para inserir os dados do cartão.
                      </p>
                    </div>
                  </TabsContent>
                  <TabsContent value="pix">
                    <div className="bg-green-50 rounded-xl p-4 text-sm text-gray-600">
                      <p className="flex items-center gap-2">
                        <QrCode className="w-4 h-4 text-green-600" />
                        Um QR Code será gerado para pagamento instantâneo. Após confirmação, sua conta é ativada automaticamente.
                      </p>
                    </div>
                  </TabsContent>
                </Tabs>
              </div>

              {error && (
                <div className="bg-red-50 border border-red-200 text-red-700 p-4 rounded-xl text-sm font-medium">
                  {error}
                </div>
              )}

              <Button
                type="submit"
                disabled={submitting}
                className="w-full bg-[#0A05A1] hover:bg-[#0A05A1]/90 text-white py-6 text-base font-bold rounded-xl shadow-lg"
                size="lg"
              >
                {submitting ? (
                  <><Loader2 className="w-5 h-5 mr-2 animate-spin" /> Processando...</>
                ) : (
                  <>
                    {formaPagamento === "cartao" ? <CreditCard className="w-5 h-5 mr-2" /> : <QrCode className="w-5 h-5 mr-2" />}
                    {formaPagamento === "cartao" ? "Pagar com Cartão" : "Gerar PIX"} — R$ {parseFloat(plano.valor).toLocaleString("pt-BR", { minimumFractionDigits: 2 })}
                  </>
                )}
              </Button>

              <p className="text-center text-xs text-gray-400 flex items-center justify-center gap-1">
                <Shield className="w-3 h-3" /> Pagamento processado pelo Mercado Pago com total segurança.
              </p>
            </form>
          </div>
        </div>
      </div>
    </div>
  );
};

export default Checkout;
