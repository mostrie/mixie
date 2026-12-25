import { mount } from 'svelte';
import './app.css';
import App from './App.svelte';
import Login from './Login.svelte';

const data = window.mixieBootstrap;
mount(data.page === 'login' ? Login : App, { target: document.getElementById('app'), props: { data } });
