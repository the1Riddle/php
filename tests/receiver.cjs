// Loopback only. Emit just the fields used by the tests, never credentials.
const { Server } = require('socket.io');
const fs = require('node:fs');
const [mode, port, dir] = process.argv.slice(2);
const print = data => console.log(JSON.stringify(data));
let attempts = 0;
function request(req, res) {
    if (req.method === 'GET' && req.url === (mode === 'default' ? '/api' : '/ready')) return res.end('ok');
    if (req.method !== 'POST') return res.writeHead(404).end();
    let body = '';
    req.on('data', chunk => body += chunk);
    req.on('end', () => {
        print({http: JSON.parse(body), key: req.headers['idempotency-key']});
        attempts++;
        if (mode === 'retry' && attempts === 1) return res.writeHead(503).end();
        if (mode === 'slow' && attempts === 1) return setTimeout(() => res.end(), 700);
        res.writeHead(mode === 'denied' ? 401 : 200).end();
    });
}
const server = mode === 'tls' ? require('node:https').createServer({
    key: fs.readFileSync(dir + '/key.pem'), cert: fs.readFileSync(dir + '/cert.pem')
}, request) : require('node:http').createServer(request);
const io = new Server(server, {
    path: '/api/socket.io',
    allowRequest: (_, done) => setTimeout(() => done(null, true), mode === 'delay' ? 700 : 0)
});
io.on('connection', socket => {
    socket.on('join', data => print({joined: data.room, agent: socket.handshake.headers['user-agent']}));
    socket.on('log', event => print({socket: event.data}));
});
server.listen(Number(port), '127.0.0.1', () => print({port: server.address().port}));
