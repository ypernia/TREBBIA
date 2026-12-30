const scenes = {
    reservas: ['Portal de reservas', 'Portal público de reservas con servicio, profesional y horarios'],
    agenda: ['Agenda semanal', 'Agenda semanal de TREBBIA con citas de demostración'],
    jornada: ['Mi calendario', 'Calendario de trabajo del negocio de demostración'],
    clientes: ['Clientes', 'Listado de clientes con datos ficticios'],
};
const shot = document.querySelector('#shot');
const title = document.querySelector('#shot-title');
const link = document.querySelector('#shot-link');
const buttons = document.querySelectorAll('[data-shot]');
const directory = shot ? new URL('.', shot.src) : null;
for (const button of buttons) {
    button.addEventListener('click', () => {
        const name = button.dataset.shot;
        const [heading, description] = scenes[name];
        shot.src = new URL(name + '.webp', directory);
        link.href = shot.src;
        shot.alt = description;
        title.textContent = heading;
        for (const step of buttons) step.setAttribute('aria-pressed', String(step === button));
    });
}
